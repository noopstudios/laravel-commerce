<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Noop\Commerce\Billing;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Events\PayableSettled;
use Noop\Commerce\Exceptions\CommerceException;
use Noop\Commerce\Exceptions\DocumentNotIssuable;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Filament\Actions\RecordPaymentAction;
use Noop\Commerce\Filament\Resources\Orders\OrderResource;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\OrderItem;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Tests\Fixtures\Booking;
use Noop\Commerce\Tests\Fixtures\LosingOnPlatform;
use Noop\Commerce\Tests\Fixtures\User;
use Noop\Eupago\Facades\Eupago;
use Noop\Eupago\Models\PaymentAttempt;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Settings\MoloniSettings;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

// What must hold on both Moloni platforms, and when an installation moves from one to the other.

beforeEach(fn () => travelTo(Carbon::parse('2026-12-10 10:00:00')));

// The cart of platformDraft() costs 30.16 on classic and 30.18 on Moloni ON.
dataset('platforms', ['classic' => ['classic', 3016], 'on' => ['on', 3018]]);

/**
 * A draft whose VAT the platforms round differently: 0.014 + 23% is 0.01722, which classic makes
 * 0.01 and 0.00, and Moloni ON 0.02 with VAT.
 */
function platformDraft(BillingFlow $flow = BillingFlow::PayFirst): Order
{
    $order = Order::factory()->create([
        'billing_flow' => $flow,
        'buyer_type' => User::class,
        'buyer_id' => 7,
        'billing_vat' => '509999999',
        'is_business' => true,
    ]);

    foreach ([['A', '0.014', 1], ['B', '0.014', 1], ['C', '0.11', 1], ['D', '8.13008', 3]] as [$name, $price, $quantity]) {
        $order->addItem(['name' => $name, 'unit_net_price' => $price, 'tax_rate' => 23], $quantity);
    }

    return $order;
}

function platformOrder(BillingFlow $flow = BillingFlow::PayFirst): Order
{
    $order = platformDraft($flow);
    $order->confirm();

    return $order;
}

function platformPay(Order $order, int $cents): Payment
{
    return Commerce::recordPayment([[$order, $cents]], PaymentMethod::Transfer, now());
}

function platformDocument(Order|Payment $invoiceable, DocumentType $type): ?InvoiceDocument
{
    return InvoiceDocument::query()->where('type', $type)
        ->where('invoiceable_type', $invoiceable->getMorphClass())->where('invoiceable_id', $invoiceable->getKey())
        ->latest('id')->first();
}

function platformCount(DocumentType $type): int
{
    return InvoiceDocument::query()->where('type', $type)->count();
}

/**
 * Adopts a document as Moloni::adopt() leaves it, without reading it from Moloni, which showed
 * $reconciled cents of it settled by the documents $by.
 *
 * @param  list<int>  $by
 */
function platformAdopt(Order $order, DocumentType $type, int $cents, int $reconciled = 0, array $by = []): InvoiceDocument
{
    $document = Moloni::adoptKnown(new KnownDocument($type, 500, 1, 'BY-HAND', 'X/1', $cents, '509999999', now()), $order);
    $document->update(['customer_id' => 1, 'payload' => ['adopted' => ['source' => 'moloni', 'creditable' => false, 'reconciled_cents' => $reconciled, 'reverse_document_ids' => $by]]]);

    return $document;
}

/** Adopts a receipt or credit note taking $cents off the invoice. */
function platformAdoptOn(InvoiceDocument $invoice, DocumentType $type, int $id, int $cents, Order|Payment $owner): InvoiceDocument
{
    $payload = $invoice->payload;
    // A known document only settles or credits known ones.
    $invoice->update(['payload' => ['adopted' => ['source' => 'known']]]);
    $document = Moloni::adoptKnown(new KnownDocument($type, $id, 1, "BY-HAND-{$id}", "X/{$id}", $cents, '509999999', now(), [[$invoice, $cents]]), $owner);
    $invoice->update(['payload' => $payload]);

    return $document;
}

/** The order can be charged up to this amount, and not a cent more. */
function expectChargeableUpTo(Order $order, int $cents, string $refusal): void
{
    $billing = app(Billing::class);

    if ($cents > 0) {
        $billing->assertChargeable($order, $cents);
    }

    expect(fn () => $billing->assertChargeable($order, $cents + 1))->toThrow(DocumentNotIssuable::class, $refusal);
}

/** Runs $during as if the process died before its after-commit sync. */
function platformWithoutSync(Closure $during): mixed
{
    $billing = Mockery::mock(Billing::class)->makePartial();
    $billing->shouldReceive('sync');
    app()->instance(Billing::class, $billing);

    try {
        return $during();
    } finally {
        app()->forgetInstance(Billing::class);
    }
}

it('charges a circuit A order exactly what its invoice-receipt has', function (string $platform, int $total) {
    config(['moloni.platform' => $platform]);
    Moloni::fake();
    $eupago = Eupago::fake();
    $order = platformOrder();

    $attempt = Commerce::multibanco($order);
    assert($attempt instanceof PaymentAttempt);
    $eupago->pay($attempt);

    $document = platformDocument($order, DocumentType::InvoiceReceipt);
    expect($attempt->amount_cents)->toBe($total)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and((int) $order->items()->sum('total_cents'))->toBe($total)
        ->and($document?->status)->toBe(DocumentStatus::Issued)
        ->and($document?->platform)->toBe($platform)
        ->and($document?->expected_total_cents)->toBe($total);
})->with('platforms');

it('settles invoices to the cent with partial and joint receipts', function (string $platform, int $total) {
    config(['moloni.platform' => $platform]);
    Moloni::fake();
    $first = platformOrder(BillingFlow::InvoiceFirst);
    $second = platformOrder(BillingFlow::InvoiceFirst);

    platformPay($first, 1000);
    $joint = Commerce::recordPayment([[$first, $total - 1000], [$second, $total]], PaymentMethod::Transfer, now());

    expect(platformCount(DocumentType::Receipt))->toBe(2)
        ->and(platformDocument($joint, DocumentType::Receipt)?->expected_total_cents)->toBe(2 * $total - 1000);

    foreach ([$first, $second] as $order) {
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(platformDocument($order, DocumentType::Invoice)?->expected_total_cents)->toBe($total)
            ->and(platformDocument($order, DocumentType::Invoice)?->outstandingCents())->toBe(0);
    }
})->with('platforms');

it('owes what the invoice owes after a credit note', function (string $platform) {
    config(['moloni.platform' => $platform]);
    Moloni::fake();
    $order = platformOrder(BillingFlow::InvoiceFirst);
    $invoice = platformDocument($order, DocumentType::Invoice);
    assert($invoice !== null);

    Moloni::creditNote($invoice, [new CreditLine(0, 1), new CreditLine(3, 1)]);
    $due = Commerce::dueCents($order);

    expect($due)->toBe($invoice->outstandingCents())->toBeLessThan($order->total_cents);

    platformPay($order, $due);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($invoice->outstandingCents())->toBe(0);
})->with('platforms');

it('issues nothing else for an order whose pro-forma was converted', function (string $platform, int $total) {
    config(['moloni.platform' => $platform]);
    Moloni::fake();
    $order = platformOrder();
    $proforma = Moloni::proforma($order, 'quote-1');

    $document = Moloni::convert($proforma, new PaymentData('transfer', now(), $order->total_cents));
    platformPay($order, $total);

    expect($proforma->expected_total_cents)->toBe($total)
        ->and($document->expected_total_cents)->toBe($total)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(InvoiceDocument::query()->count())->toBe(2);
})->with('platforms');

it('recovers the documents a lost sync missed', function (string $platform, int $total) {
    config(['moloni.platform' => $platform]);
    Moloni::fake();
    [$paidFirst, $invoicedFirst, $payment] = platformWithoutSync(function () use ($total) {
        platformPay($paidFirst = platformOrder(), $total);

        return [$paidFirst, $invoicedFirst = platformOrder(BillingFlow::InvoiceFirst), platformPay($invoicedFirst, 500)];
    });
    expect(InvoiceDocument::query()->count())->toBe(0);

    Artisan::call('commerce:recover');

    expect(platformDocument($paidFirst, DocumentType::InvoiceReceipt)?->expected_total_cents)->toBe($total)
        ->and(platformDocument($invoicedFirst, DocumentType::Invoice)?->expected_total_cents)->toBe($total)
        ->and(platformDocument($payment, DocumentType::Receipt)?->expected_total_cents)->toBe(500);
})->with('platforms');

it('does not confirm an order Moloni ON could never invoice', function (Closure $spoil) {
    $order = platformDraft();
    $spoil($order);
    config(['moloni.platform' => 'on']);

    expect(fn () => $order->confirm())->toThrow(DocumentNotIssuable::class, 'too long for Moloni ON')
        ->and($order->refresh()->status)->toBe(OrderStatus::Draft);

    config(['moloni.platform' => 'classic']);
    $order->confirm();

    expect($order->status)->toBe(OrderStatus::PendingPayment);
})->with([
    'line name' => [fn (Order $order) => $order->addItem(['name' => str_repeat('x', 251), 'unit_net_price' => '1', 'tax_rate' => 23])],
    'product reference' => [fn (Order $order) => $order->addItem(['name' => 'E', 'reference' => str_repeat('x', 51), 'unit_net_price' => '1', 'tax_rate' => 23])],
    'customer reference' => [fn (Order $order) => $order->update(['customer_reference' => str_repeat('x', 251)])],
]);

it('confirms an order with an adopted invoice only for the total of that invoice', function (int $invoiced, bool $confirms) {
    config(['moloni.platform' => 'on']);
    Moloni::fake();
    $order = platformDraft(BillingFlow::InvoiceFirst);
    // Never sent, so its length does not matter.
    $order->addItem(['name' => str_repeat('x', 251), 'unit_net_price' => '0', 'tax_rate' => 23]);
    Moloni::adoptKnown(new KnownDocument(DocumentType::Invoice, 500, 1, 'LEGACY-1', 'FT/1', $invoiced, '509999999', now()), $order);

    $confirms ? $order->confirm() : expect(fn () => $order->confirm())->toThrow(DocumentNotIssuable::class, '30.18');

    expect($order->refresh()->status)->toBe($confirms ? OrderStatus::PendingPayment : OrderStatus::Draft);
})->with(['the same' => [3018, true], 'a cent off' => [3017, false]]);

it('confirms a draft of the other platform with every amount computed again', function () {
    $order = platformDraft();
    expect($order->total_cents)->toBe(3016);
    config(['moloni.platform' => 'on']);

    $order->confirm();

    expect($order->total_cents)->toBe(3018)
        ->and((int) $order->items()->sum('total_cents'))->toBe(3018);
});

it('neither charges nor invoices an order confirmed for the total of the other platform', function () {
    Exceptions::fake();
    Moloni::fake();
    Eupago::fake();
    $paidFirst = platformOrder();
    $invoicedFirst = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    config(['moloni.platform' => 'on']);

    foreach ([
        fn () => Commerce::multibanco($paidFirst),
        fn () => Commerce::mbway($invoicedFirst, '912345678', 100),
        fn () => app(Billing::class)->sync($invoicedFirst, retryFailed: true),
    ] as $act) {
        expect($act)->toThrow(DocumentNotIssuable::class, 'has a total of 30.16, but its Moloni document has 30.18');
    }

    expect(PaymentAttempt::query()->count())->toBe(0)
        ->and(OrderResource::documentMissing($invoicedFirst))->toBeTrue();

    // Money already received is recorded; the document it cannot have is reported, once.
    platformPay($paidFirst, 3016);
    Exceptions::assertReportedCount(1);
    Artisan::call('commerce:recover');
    Artisan::call('commerce:recover');

    expect($paidFirst->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(OrderResource::documentMissing($paidFirst))->toBeTrue()
        ->and(InvoiceDocument::query()->count())->toBe(0);
    // By the payment, and by recover once for each order.
    Exceptions::assertReportedCount(3);
});

it('waits for no receipt of an invoice of the other platform, and never invoices it again', function () {
    Exceptions::fake();
    Moloni::fake();
    $order = platformOrder(BillingFlow::InvoiceFirst);
    $invoice = platformDocument($order, DocumentType::Invoice);
    assert($invoice !== null);
    Moloni::creditNote($invoice, [new CreditLine(3, 1)]);
    $due = Commerce::dueCents($order);
    config(['moloni.platform' => 'on']);

    // Its credit note still counts.
    expect($due)->toBeLessThan(3016)
        ->and(Commerce::dueCents($order))->toBe($due);

    $payment = platformPay($order, $due);

    Exceptions::assertReportedCount(1);
    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(OrderResource::documentMissing($order))->toBeTrue()
        ->and(fn () => app(Billing::class)->sync($order, retryFailed: true))->toThrow(DocumentNotIssuable::class, 'another Moloni platform')
        ->and(platformCount(DocumentType::Receipt))->toBe(0)
        ->and(platformCount(DocumentType::Invoice))->toBe(1);

    config(['moloni.platform' => 'classic']);
    Artisan::call('commerce:recover');

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued)
        ->and($invoice->outstandingCents())->toBe(0);
});

it('does not settle invoices of the two platforms with one receipt', function () {
    Moloni::fake();
    $classic = platformOrder(BillingFlow::InvoiceFirst);
    config(['moloni.platform' => 'on']);
    $on = platformOrder(BillingFlow::InvoiceFirst);

    expect(RecordPaymentAction::jointCandidates($on))->toBe([])
        ->and(fn () => Commerce::recordPayment([[$on, 100], [$classic, 100]], PaymentMethod::Transfer, now()))->toThrow(CommerceException::class, 'another Moloni platform')
        ->and(Payment::query()->count())->toBe(0);
});

it('says when a document was left unconfirmed on the other platform', function (BillingFlow $flow) {
    Exceptions::fake();
    $moloni = Moloni::fake();
    $order = platformDraft($flow);

    if ($flow === BillingFlow::InvoiceFirst) {
        $moloni->failNext(FailureType::Unknown);
        $order->confirm();
    } else {
        $order->confirm();
        $moloni->failNext(FailureType::Unknown);
        platformPay($order, 3016);
    }

    app(Billing::class)->sync($order, retryFailed: true);
    expect(OrderResource::documentMissing($order->refresh()))->toBeFalse();

    config(['moloni.platform' => 'on']);

    expect(OrderResource::documentMissing($order))->toBeTrue()
        ->and(fn () => app(Billing::class)->sync($order, retryFailed: true))->toThrow(DocumentNotIssuable::class, 'another Moloni platform')
        ->and(InvoiceDocument::query()->count())->toBe(1);
})->with(BillingFlow::cases());

it('issues the receipt of a new invoice when the one of the other platform failed', function () {
    Exceptions::fake();
    $moloni = Moloni::fake();
    // 12.30 on both platforms.
    $order = Order::factory()->create(['billing_flow' => BillingFlow::InvoiceFirst]);
    $order->addItem(['name' => 'Consulting', 'unit_net_price' => '10', 'tax_rate' => 23]);
    $order->confirm();
    $moloni->failNext(FailureType::Validation);
    $payment = platformPay($order, 500);
    $invoice = platformDocument($order, DocumentType::Invoice);
    assert($invoice !== null);
    Moloni::cancel($invoice, 'Moved');
    config(['moloni.platform' => 'on']);

    app(Billing::class)->sync($order, retryFailed: true);

    $receipt = platformDocument($payment, DocumentType::Receipt);
    expect($receipt?->status)->toBe(DocumentStatus::Issued)
        ->and($receipt?->platform)->toBe('on')
        ->and(platformCount(DocumentType::Receipt))->toBe(2);
});

it('waits for a document lost on Moloni ON without failing it or issuing another', function () {
    Exceptions::fake();
    config(['moloni.platform' => 'on', 'moloni.queue_connection' => 'sync']);
    MoloniSettings::fake([
        'company_id' => 1,
        'document_sets' => array_fill_keys(array_column(DocumentType::cases(), 'value'), 1),
        'payment_methods' => ['transfer' => 1],
        'maturity_dates' => [0 => 1],
        'default_category_id' => null,
        'default_unit_id' => null,
        'default_product_id' => null,
        'tax_overrides' => [],
        'exemption_reasons' => [],
        'vies_unavailable' => 'charge',
        'fiscal_zone' => 'PT',
    ], loadMissingValues: false);
    app()->instance(Platform::class, $on = new LosingOnPlatform);
    $order = platformOrder(BillingFlow::InvoiceFirst);
    $payment = platformPay($order, 500);
    $invoice = platformDocument($order, DocumentType::Invoice);
    assert($invoice !== null);

    travel(4)->minutes();
    app(Billing::class)->sync($order, retryFailed: true);
    Artisan::call('commerce:recover');
    Moloni::reconcile($invoice);

    expect($invoice->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and(OrderResource::documentMissing($order->refresh()))->toBeFalse()
        ->and($on->inserts)->toBe(1)
        ->and(InvoiceDocument::query()->count())->toBe(1);

    travel(61)->seconds();
    Moloni::reconcile($invoice);

    // Sent once more, and the receipt that waited for it follows.
    expect($invoice->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($invoice->error_type)->toBeNull()
        ->and($on->issued)->toBe([7002 => 3018, 7003 => 500])
        ->and(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued);
    Exceptions::assertNothingReported();
});

it('requests nothing in place of a lost document reissued and still unconfirmed', function (string $platform, int $total) {
    config(['moloni.platform' => $platform]);
    $moloni = Moloni::fake();
    $order = platformOrder();
    $moloni->failNext(FailureType::Unknown);
    platformPay($order, $total);
    $lost = platformDocument($order, DocumentType::InvoiceReceipt);
    assert($lost !== null);
    $moloni->failNext(FailureType::Unknown);
    $reissued = Moloni::reissue($lost);

    app(Billing::class)->sync($order, retryFailed: true);
    Artisan::call('commerce:recover');

    expect($reissued->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and(OrderResource::documentMissing($order->refresh()))->toBeFalse()
        ->and(InvoiceDocument::query()->count())->toBe(2);
})->with('platforms');

it('refuses to charge a host payable whose invoice data cannot be read', function () {
    Eupago::fake();
    $booking = new class extends Booking
    {
        public function toInvoiceData(): InvoiceData
        {
            throw new RuntimeException('The booking has no room.');
        }
    };
    $booking->forceFill(['id' => 1]);

    try {
        Commerce::multibanco($booking);
        $refusal = null;
    } catch (DocumentNotIssuable $e) {
        $refusal = $e;
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal?->getMessage())->not->toContain('The booking has no room.')
        ->and($refusal?->getPrevious())->toBeInstanceOf(RuntimeException::class)
        ->and(PaymentAttempt::query()->count())->toBe(0);
});

it('reports an invoice requested for another total than the order, and keeps it', function () {
    Exceptions::fake();
    Moloni::fake();
    $order = new class extends Order
    {
        public static int $reads = 0;

        /** Costs a cent more from the third read on: the one that Moloni freezes. */
        public function toInvoiceData(): InvoiceData
        {
            $data = parent::toInvoiceData();

            return ++self::$reads < 3 ? $data : new InvoiceData(customer: $data->customer, lines: [...$data->lines, new InvoiceLine('Late', 1, '0.01', 0, 'M07')]);
        }
    };
    $order->forceFill(platformDraft(BillingFlow::InvoiceFirst)->getAttributes());
    $order->exists = true;

    $order->confirm();

    Exceptions::assertReported(fn (DocumentNotIssuable $e) => str_contains($e->getMessage(), 'has a total of 30.16, but its Moloni document has 30.17'));
    expect($order->refresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(platformDocument($order, DocumentType::Invoice)?->status)->toBe(DocumentStatus::Issued)
        ->and(platformDocument($order, DocumentType::Invoice)?->expected_total_cents)->toBe(3017);
});

it('charges an order confirmed before its invoice was adopted only up to what that invoice owes', function () {
    Moloni::fake();
    Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    platformAdopt($order, DocumentType::Invoice, 3015);

    expect(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, '30.15')
        ->and(Commerce::multibanco($order, 3015)->getAttribute('amount_cents'))->toBe(3015);

    // Its receipt counts.
    $payment = platformPay($order, 1000);

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued)
        ->and(fn () => Commerce::mbway($order, '912345678', 2016))->toThrow(DocumentNotIssuable::class, '20.15')
        ->and(Commerce::mbway($order, '912345678', 2015)->getAttribute('amount_cents'))->toBe(2015);
});

it('charges the whole order when its adopted invoice is a cent more', function () {
    Moloni::fake();
    Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    platformAdopt($order, DocumentType::Invoice, 3017);

    expect(Commerce::multibanco($order)->getAttribute('amount_cents'))->toBe(3016);
});

it('does not charge an order again when its adopted document is an invoice-receipt', function () {
    Moloni::fake();
    Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    platformAdopt($order, DocumentType::InvoiceReceipt, 3016);

    expect(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, '0.00')
        ->and(PaymentAttempt::query()->count())->toBe(0);
});

it('counts a payment once against its adopted invoice, with or without its receipt', function () {
    Exceptions::fake();
    $moloni = Moloni::fake();
    Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    platformAdopt($order, DocumentType::Invoice, 3015);
    $moloni->failNext(FailureType::Validation);
    $payment = platformPay($order, 1000);

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Failed)
        ->and(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, 'only has 20.15 left');
    expectChargeableUpTo($order, 2015, 'only has 20.15 left');

    app(Billing::class)->sync($order, retryFailed: true);

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued);
    expectChargeableUpTo($order, 2015, 'only has 20.15 left');

    // One recorded without a receipt yet, then voided.
    $other = platformWithoutSync(fn () => platformPay($order, 500));
    expectChargeableUpTo($order, 1515, 'only has 15.15 left');
    Commerce::voidPayment($other, 'Wrong');
    expectChargeableUpTo($order, 2015, 'only has 20.15 left');
});

it('takes the credit notes of an adopted invoice off what can be charged', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3015);
    platformAdoptOn($invoice, DocumentType::CreditNote, 501, 1000, $order);
    platformWithoutSync(fn () => platformPay($order, 500));

    expectChargeableUpTo($order, 1515, 'only has 15.15 left');
});

it('does not charge again what Moloni showed settled on an adopted invoice', function () {
    Moloni::fake();
    Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 3016);

    expect(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, 'Moloni shows 30.16 settled on X/1 by documents not adopted here')
        ->and(PaymentAttempt::query()->count())->toBe(0);
});

it('keeps what Moloni showed settled apart from what is paid later, until it is imported', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 1000);
    expectChargeableUpTo($order, 2016, 'Moloni shows 10.00 settled');

    // Its receipt hides the gap in adoptionGapCents(), not the debt.
    platformPay($order, 1000);
    expect($invoice->adoptionGapCents())->toBe(0);
    expectChargeableUpTo($order, 1016, 'Moloni shows 10.00 settled');

    // The imported payment may or may not be that settlement: its receipt tells.
    $payment = Commerce::importPayment([[$order, 1000]], PaymentMethod::Transfer, now(), 'old-1');
    expectChargeableUpTo($order, 16, 'Moloni shows 10.00 settled');
    $receipt = platformAdoptOn($invoice, DocumentType::Receipt, 502, 1000, $payment);
    expectChargeableUpTo($order, 1016, 'only has 10.16 left');

    // Undone in Moloni and here, it is owed again.
    $receipt->update(['status' => DocumentStatus::Voided]);
    Commerce::voidPayment($payment, 'Returned');
    expectChargeableUpTo($order, 2016, 'only has 20.16 left');
});

it('counts an imported payment once when its receipt was adopted for the order', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 1000, by: [502]);
    platformAdoptOn($invoice, DocumentType::Receipt, 502, 1000, $order);
    Commerce::importPayment([[$order, 1000]], PaymentMethod::Transfer, now(), 'old-1');

    expectChargeableUpTo($order, 2016, 'only has 20.16 left');
});

it('takes off both an imported payment and what Moloni showed settled by something else', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 1000, by: [501]);
    $payment = Commerce::importPayment([[$order, 1000]], PaymentMethod::Transfer, now(), 'old-1');
    expectChargeableUpTo($order, 1016, 'Moloni shows 10.00 settled on X/1 by documents not adopted here');

    platformAdoptOn($invoice, DocumentType::Receipt, 502, 1000, $payment);
    expectChargeableUpTo($order, 1016, 'Moloni shows 10.00 settled');
    platformAdoptOn($invoice, DocumentType::CreditNote, 501, 1000, $order);
    expectChargeableUpTo($order, 1016, 'only has 10.16 left');
});

it('takes a receipt adopted for the order for that of an imported payment only when the amounts agree', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3016);
    platformAdoptOn($invoice, DocumentType::Receipt, 502, 500, $order);
    Commerce::importPayment([[$order, 1000]], PaymentMethod::Transfer, now(), 'old-1');

    expectChargeableUpTo($order, 1516, 'only has 15.16 left');
});

it('counts a payment once when its receipt changes while the charge is checked', function (bool $issued) {
    Exceptions::fake();
    $moloni = Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    platformAdopt($order, DocumentType::Invoice, 3015);
    $pay = fn () => platformPay($order, 1000);
    $payment = $issued ? $pay() : platformWithoutSync($pay);
    $changed = 0;
    // Whatever is read first, the receipt fails, or is issued, right after the payments are read.
    DB::listen(function (QueryExecuted $query) use ($order, $payment, $issued, &$changed) {
        if ($changed === 0 && str_starts_with($query->sql, 'select * from "payment_allocations"')) {
            $changed++;
            $issued
                ? platformDocument($payment, DocumentType::Receipt)?->update(['status' => DocumentStatus::Failed])
                : app(Billing::class)->sync($order);
        }
    });

    app(Billing::class)->assertChargeable($order, 2015);
    expect($changed)->toBe(1)
        ->and(platformDocument($payment, DocumentType::Receipt)?->status)->toBe($issued ? DocumentStatus::Failed : DocumentStatus::Issued);

    $issued ? app(Billing::class)->sync($order, retryFailed: true) : null;
    $changed = 0;
    expect(fn () => app(Billing::class)->assertChargeable($order, 2016))->toThrow(DocumentNotIssuable::class, 'only has 20.15 left');
})->with(['it fails' => [true], 'it is issued' => [false]]);

it('issues against the new invoice the receipt that failed on the replaced one', function (BillingFlow $flow, Closure $replace) {
    Exceptions::fake();
    $moloni = Moloni::fake();
    $order = platformOrder($flow);
    $invoice = $flow === BillingFlow::InvoiceFirst ? platformDocument($order, DocumentType::Invoice) : Moloni::invoice($order);
    assert($invoice !== null);
    $moloni->failNext(FailureType::Validation);
    $payment = platformPay($order, 3016);
    $replace($invoice, $order);
    $sync = fn () => app(Billing::class)->sync($order, retryFailed: true);

    // Fails again, then is sent again under its own key, while another sync gets there first.
    $moloni->failNext(FailureType::Validation);
    $sync();
    $failed = platformDocument($payment, DocumentType::Receipt);
    expect(platformCount(DocumentType::Receipt))->toBe(2)
        ->and($failed?->status)->toBe(DocumentStatus::Failed);
    $nested = 0;
    DB::listen(function (QueryExecuted $query) use ($sync, &$nested) {
        if ($nested === 0 && str_contains($query->sql, '"payment_allocations"."payment_id"')) {
            $nested++;
            $sync();
        }
    });
    $sync();
    $sync();

    expect($nested)->toBe(1)
        ->and(platformCount(DocumentType::Receipt))->toBe(2)
        ->and($failed?->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and(platformDocument($order, DocumentType::Invoice)?->is($invoice))->toBeFalse()
        ->and(platformDocument($order, DocumentType::Invoice)?->outstandingCents())->toBe(0)
        ->and(OrderResource::documentMissing($order->refresh()))->toBeFalse();
})->with(BillingFlow::cases())->with([
    'reissued' => [fn (InvoiceDocument $invoice) => Moloni::reissue($invoice)],
    'cancelled' => [function (InvoiceDocument $invoice, Order $order) {
        Moloni::cancel($invoice, 'Another total');
        Moloni::invoice($order);
    }],
]);

it('requests nothing else while the first receipt of a payment may still exist', function (DocumentStatus $status) {
    Moloni::fake();
    $order = platformOrder(BillingFlow::InvoiceFirst);
    $payment = platformPay($order, 3016);
    platformDocument($payment, DocumentType::Receipt)?->update(['status' => $status]);
    // Replaced behind the package's back: Moloni::reissue() and cancel() refuse it.
    platformDocument($order, DocumentType::Invoice)?->update(['status' => DocumentStatus::Superseded]);
    Moloni::invoice($order);

    app(Billing::class)->sync($order, retryFailed: true);

    expect(platformCount(DocumentType::Receipt))->toBe(1);
})->with(DocumentStatus::live());

it('charges a circuit A order in full once its smaller adopted invoice is cancelled', function () {
    Moloni::fake();
    $eupago = Eupago::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    $invoice = platformAdopt($order, DocumentType::Invoice, 3015);
    expect(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, 'only has 30.15 left');

    Moloni::cancel($invoice, 'Another total');
    travel(1)->minute();
    $attempt = Commerce::multibanco($order);
    assert($attempt instanceof PaymentAttempt);
    $eupago->pay($attempt);

    expect(platformDocument($order, DocumentType::InvoiceReceipt)?->expected_total_cents)->toBe(3016);
});

it('requests by itself no receipt of an invoice the application only told it about, in circuit A', function () {
    Exceptions::fake();
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    $invoice = Moloni::adoptKnown(new KnownDocument(DocumentType::Invoice, 500, 1, 'BY-HAND', 'X/1', 3016, '509999999', now()), $order);

    $payment = platformPay($order, 3016);
    Artisan::call('commerce:recover');

    Exceptions::assertNothingReported();
    expect(OrderResource::documentMissing($order->refresh()))->toBeTrue()
        ->and(fn () => app(Billing::class)->sync($order, retryFailed: true))->toThrow(MoloniException::class);

    Moloni::adoptKnown(new KnownDocument(DocumentType::Receipt, 501, 1, 'BY-HAND-R', 'R/1', 3016, '509999999', now(), [[$invoice, 3016]]), $payment);
    app(Billing::class)->sync($order, retryFailed: true);

    expect(OrderResource::documentMissing($order))->toBeFalse()
        ->and(platformCount(DocumentType::Receipt))->toBe(1);
});

it('does not take a receipt issued after the adoption for what Moloni showed settled then', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));
    $invoice = platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 1000, by: [502]);
    platformAdoptOn($invoice, DocumentType::Receipt, 503, 500, $order);

    expectChargeableUpTo($order, 1516, 'Moloni shows 10.00 settled');
});

it('does not charge an order whose document Moloni issued for another total, until it is replaced', function (BillingFlow $flow) {
    Exceptions::fake();
    Moloni::fake();
    Eupago::fake();
    $order = platformOrder($flow);
    $invoice = $flow === BillingFlow::InvoiceFirst ? platformDocument($order, DocumentType::Invoice) : Moloni::invoice($order);
    assert($invoice !== null);
    $invoice->update(['error_type' => IssueDocument::TOTAL_MISMATCH, 'error_message' => 'Moloni computed a total of 30.15 instead of 30.16.']);

    expect(fn () => Commerce::multibanco($order))->toThrow(DocumentNotIssuable::class, "Moloni issued {$invoice->document_number} for another total")
        ->and(PaymentAttempt::query()->count())->toBe(0);

    Moloni::cancel($invoice, 'Another total');
    app(Billing::class)->sync($order, retryFailed: true);

    expect(Commerce::multibanco($order)->getAttribute('amount_cents'))->toBe(3016);
})->with(BillingFlow::cases());

it('records what is paid for an order whose document Moloni issued for another total', function () {
    Moloni::fake();
    $eupago = Eupago::fake();
    $order = platformOrder(BillingFlow::InvoiceFirst);
    $attempt = Commerce::multibanco($order, 1000);
    assert($attempt instanceof PaymentAttempt);
    platformDocument($order, DocumentType::Invoice)?->update(['error_type' => IssueDocument::TOTAL_MISMATCH]);

    $eupago->pay($attempt);
    platformPay($order->refresh(), 2016);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::query()->where('needs_review', true)->count())->toBe(0);
});

it('charges an order whose pro-forma was converted only when it became an invoice', function (?FailureType $failure) {
    $moloni = Moloni::fake();
    Eupago::fake();
    [$settled, $owing] = [platformOrder(), platformOrder()];
    $quote = Moloni::proforma($settled, 'quote-1');
    $failure === null ?: $moloni->failNext($failure);
    Moloni::convert($quote, new PaymentData('transfer', now(), 3016));
    Moloni::convert(Moloni::proforma($owing, 'quote-2'));

    expect(fn () => Commerce::multibanco($settled))->toThrow(DocumentNotIssuable::class, 'only has 0.00 left')
        ->and(Commerce::multibanco($owing)->getAttribute('amount_cents'))->toBe(3016);
})->with(['issued' => [null], 'unconfirmed' => [FailureType::Unknown]]);

it('does not confirm a free order whose adopted document has a total', function (DocumentType $type) {
    Event::fake([PayableSettled::class]);
    Moloni::fake();
    [$invoiced, $free] = [Order::factory()->create(), Order::factory()->create()];
    $invoiced->addItem(['name' => 'Gift', 'unit_net_price' => '0', 'tax_rate' => 23]);
    $free->addItem(['name' => 'Gift', 'unit_net_price' => '0', 'tax_rate' => 23]);
    platformAdopt($invoiced, $type, 3016);

    expect(fn () => $invoiced->confirm())->toThrow(DocumentNotIssuable::class, 'has a total of 0.00, but its Moloni document has 30.16')
        ->and($invoiced->refresh()->status)->toBe(OrderStatus::Draft);
    Event::assertNotDispatched(PayableSettled::class);

    $free->confirm();
    expect($free->status)->toBe(OrderStatus::Paid);
})->with([DocumentType::Invoice, DocumentType::InvoiceReceipt]);

it('settles with a receipt the invoice a circuit A order already has', function (Closure $invoice) {
    Exceptions::fake();
    $moloni = Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    $invoice = $invoice($order);
    expect(OrderResource::documentMissing($order))->toBeFalse();

    $moloni->failNext(FailureType::Validation);
    $payment = platformPay($order, 3016);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Failed)
        ->and(OrderResource::documentMissing($order))->toBeTrue();

    app(Billing::class)->sync($order, retryFailed: true);
    app(Billing::class)->sync($order, retryFailed: true);
    Artisan::call('commerce:recover');

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued)
        ->and($invoice->outstandingCents())->toBe(0)
        ->and(OrderResource::documentMissing($order))->toBeFalse()
        ->and(platformCount(DocumentType::Receipt))->toBe(1)
        ->and(platformCount(DocumentType::InvoiceReceipt))->toBe(0);
    Exceptions::assertNothingReported();
})->with([
    'adopted' => [fn (Order $order) => platformAdopt($order, DocumentType::Invoice, 3016)],
    'converted' => [fn (Order $order) => Moloni::convert(Moloni::proforma($order, 'quote-1'))],
]);

it('settles the invoice of a circuit A order paid while that invoice was unconfirmed', function () {
    $moloni = Moloni::fake();
    $order = platformOrder();
    $moloni->failNext(FailureType::Unknown);
    $invoice = Moloni::invoice($order);
    $payment = platformPay($order, 3016);
    expect(InvoiceDocument::query()->count())->toBe(1);

    Moloni::reconcile($invoice);

    expect(platformDocument($payment, DocumentType::Receipt)?->status)->toBe(DocumentStatus::Issued);
});

it('requests no receipt for the imported payment of a circuit A order', function () {
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    platformAdopt($order, DocumentType::Invoice, 3016, reconciled: 3016);
    Commerce::importPayment([[$order, 3016]], PaymentMethod::Transfer, now(), 'old-1');

    app(Billing::class)->sync($order, retryFailed: true);

    expect(platformCount(DocumentType::Receipt))->toBe(0)
        ->and(OrderResource::documentMissing($order->refresh()))->toBeFalse();
});

it('says when the receipt of a circuit A order can only be issued on the other platform', function () {
    Exceptions::fake();
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder());
    platformAdopt($order, DocumentType::Invoice, 3016);
    config(['moloni.platform' => 'on']);

    platformPay($order, 3016);

    Exceptions::assertReported(DocumentNotIssuable::class);
    expect(OrderResource::documentMissing($order->refresh()))->toBeTrue()
        ->and(fn () => app(Billing::class)->sync($order, retryFailed: true))->toThrow(DocumentNotIssuable::class, 'another Moloni platform')
        ->and(platformCount(DocumentType::Receipt))->toBe(0);
});

it('lets a database concurrency error through, so the transaction is retried', function () {
    $runs = 0;
    $booking = new class extends Booking
    {
        public function toInvoiceData(): InvoiceData
        {
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        }
    };
    $booking->forceFill(['id' => 1]);
    // Its own connection: the tests' one is already in a transaction, and only the outermost is retried.
    config(['database.connections.outer' => ['driver' => 'sqlite', 'database' => ':memory:']]);

    expect(function () use ($booking, &$runs) {
        DB::connection('outer')->transaction(function () use ($booking, &$runs) {
            $runs++;
            app(Billing::class)->assertIssuable($booking);
        }, 3);
    })->toThrow(PDOException::class, 'Deadlock')
        ->and($runs)->toBe(3);
});

it('reports each different problem of a payable once', function () {
    Exceptions::fake();
    Moloni::fake();
    $order = new class extends Order
    {
        public static int $problem = 0;

        public function toInvoiceData(): InvoiceData
        {
            // The message of what is thrown changes in every read.
            return match (self::$problem) {
                1 => throw new RuntimeException('No room '.Str::random()),
                // As SQL failures, which are all thrown by the same line.
                2, 3 => throw new RuntimeException('No guest '.Str::random(), self::$problem),
                4, 5 => throw (new ModelNotFoundException)->setModel(User::class, [self::$problem]),
                default => parent::toInvoiceData(),
            };
        }
    };
    config(['commerce.models.order' => $order::class]);
    $stale = platformWithoutSync(fn () => platformOrder(BillingFlow::InvoiceFirst));

    foreach ([1, 2, 3, 4, 5, 0] as $reported => $problem) {
        $order::$problem = $problem;
        // Without a problem of its own, the total of the other platform.
        config(['moloni.platform' => $problem === 0 ? 'on' : 'classic']);
        Artisan::call('commerce:recover');
        Artisan::call('commerce:recover');
        Exceptions::assertReportedCount($reported + 1);
    }

    expect(platformDocument($stale, DocumentType::Invoice))->toBeNull();
});

it('recovers the other payables when the cache fails', function () {
    Exceptions::fake();
    Moloni::fake();
    [$stale, $order] = platformWithoutSync(function () {
        $stale = platformOrder(BillingFlow::InvoiceFirst);
        config(['moloni.platform' => 'on']);

        return [$stale, platformOrder(BillingFlow::InvoiceFirst)];
    });
    Cache::partialMock()->shouldReceive('add')->andThrow(new RuntimeException('The cache is down'));

    Artisan::call('commerce:recover');

    Exceptions::assertReported(DocumentNotIssuable::class);
    expect(platformDocument($stale, DocumentType::Invoice))->toBeNull()
        ->and(platformDocument($order, DocumentType::Invoice)?->status)->toBe(DocumentStatus::Issued);
});

it('saves at confirmation only the lines whose amounts change', function () {
    $saved = [];
    [$same, $other] = [platformDraft(), platformDraft()];
    OrderItem::saved(function (OrderItem $item) use (&$saved) {
        $saved[] = $item->name;
    });

    $same->confirm();
    expect($saved)->toBe([]);

    config(['moloni.platform' => 'on']);
    $other->confirm();
    expect($saved)->toBe(['A', 'B']);
});

it('settles an order paid under the other platform with the invoice issued by hand', function (BillingFlow $flow, DocumentType $type, int $receipts) {
    Exceptions::fake();
    Moloni::fake();
    $order = platformWithoutSync(fn () => platformOrder($flow));
    config(['moloni.platform' => 'on']);
    platformPay($order, 3016);
    expect(OrderResource::documentMissing($order->refresh()))->toBeTrue();

    platformAdopt($order, $type, 3016);
    app(Billing::class)->sync($order, retryFailed: true);

    expect(OrderResource::documentMissing($order->refresh()))->toBeFalse()
        ->and(platformCount(DocumentType::Receipt))->toBe($receipts);
})->with([
    'circuit A' => [BillingFlow::PayFirst, DocumentType::InvoiceReceipt, 0],
    'circuit B' => [BillingFlow::InvoiceFirst, DocumentType::Invoice, 1],
]);
