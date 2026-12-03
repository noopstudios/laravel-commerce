<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Noop\Commerce\Billing;
use Noop\Commerce\Contracts\Payable;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Enums\PaymentSource;
use Noop\Commerce\Events\PayableSettled;
use Noop\Commerce\Exceptions\CommerceException;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Models\PaymentAllocation;
use Noop\Commerce\Tests\Fixtures\Booking;
use Noop\Commerce\Tests\Fixtures\User;
use Noop\Moloni\Actions\AdoptDocument;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;

beforeEach(fn () => Moloni::fake());

/**
 * A draft order of 12.30 (10.00 + 23% VAT) of a business customer.
 */
function importDraft(BillingFlow $flow = BillingFlow::InvoiceFirst): Order
{
    $order = Order::factory()->create([
        'billing_flow' => $flow,
        'buyer_type' => User::class,
        'buyer_id' => 7,
        'billing_vat' => '509999999',
        'is_business' => true,
    ]);
    $order->addItem(['name' => 'Consulting', 'unit_net_price' => '10', 'tax_rate' => 23]);

    return $order;
}

/**
 * Imports an order as a host does: its invoice (or invoice-receipt), issued in Moloni before the
 * package, is adopted while it is a draft, then it is confirmed, pending payment.
 */
function importOrder(BillingFlow $flow = BillingFlow::InvoiceFirst, DocumentType $type = DocumentType::Invoice): Order
{
    $order = importDraft($flow);
    importAdopt($order, $type);
    $order->confirm();

    return $order->refresh();
}

/**
 * Adopts the order's invoice (or invoice-receipt) of 12.30.
 */
function importAdopt(Order $order, DocumentType $type = DocumentType::Invoice): InvoiceDocument
{
    return Moloni::adoptKnown(new KnownDocument($type, 500 + $order->id, 1, "LEGACY-{$order->id}", "FT/{$order->id}", 1230, '509999999', now()), $order);
}

/**
 * Adopts the receipt of an imported payment, settling $cents of the invoice.
 */
function importAdoptReceipt(Payment $payment, InvoiceDocument $invoice, int $cents): InvoiceDocument
{
    return Moloni::adoptKnown(new KnownDocument(DocumentType::Receipt, 900 + $payment->id, 1, "RC/{$payment->id}", "RC/{$payment->id}", $cents, '509999999', now(), [[$invoice, $cents]]), $payment);
}

/**
 * @param  array<array{0: Model&Payable, 1: int}>  $allocations
 */
function importPaid(array $allocations, string $externalId = 'crm-1'): Payment
{
    return Commerce::importPayment($allocations, PaymentMethod::Transfer, Carbon::parse('2025-03-10 12:00'), $externalId);
}

function importRefused(Closure $call): CommerceException
{
    try {
        $call();
    } catch (CommerceException $e) {
        return $e;
    }

    throw new RuntimeException('Expected a CommerceException.');
}

it('imports a payment of an adopted document and never requests one', function (BillingFlow $flow, DocumentType $type, int $cents, OrderStatus $status) {
    Event::fake([PayableSettled::class]);
    Exceptions::fake();
    $order = importOrder($flow, $type);

    $payment = importPaid([[$order, $cents]]);

    expect($payment->source)->toBe(PaymentSource::Import)
        ->and($payment->external_id)->toBe('crm-1')
        ->and($payment->recorded_by_id)->toBeNull()
        ->and($payment->allocations()->sole()->amount_cents)->toBe($cents)
        ->and(Commerce::dueCents($order))->toBe(1230 - $cents)
        ->and($order->status)->toBe($status);

    app(Billing::class)->sync($order, retryFailed: true);
    expect(Artisan::call('commerce:recover'))->toBe(0);

    expect(InvoiceDocument::query()->count())->toBe(1);
    Exceptions::assertNothingReported();
    Event::assertNotDispatched(PayableSettled::class);
})->with([
    'circuit B, in part' => [BillingFlow::InvoiceFirst, DocumentType::Invoice, 500, OrderStatus::PartiallyPaid],
    'circuit B, in full' => [BillingFlow::InvoiceFirst, DocumentType::Invoice, 1230, OrderStatus::Paid],
    'circuit A' => [BillingFlow::PayFirst, DocumentType::InvoiceReceipt, 1230, OrderStatus::Paid],
]);

it('stamps the order with the date of the imported payment, not the day of the import', function () {
    $order = importOrder();

    importPaid([[$order, 1230]]);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->paid_at?->toDateTimeString())->toBe('2025-03-10 12:00:00');
});

it('imports into an order that cannot receive payments: the payment already happened', function (OrderStatus $status) {
    $order = importOrder();
    $order->forceFill(['status' => $status])->save();
    expect($order->canReceivePayment())->toBeFalse();

    $payment = importPaid([[$order, 500]]);

    expect($payment->allocations()->sole()->amount_cents)->toBe(500)
        ->and(Commerce::dueCents($order))->toBe(730);
})->with([OrderStatus::Expired, OrderStatus::Cancelled]);

it('imports the payment of a host payable that is not an order, and never requests a document', function () {
    Event::fake([PayableSettled::class]);
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        $table->string('status');
        $table->timestamps();
    });
    $booking = Booking::query()->create();
    Moloni::adoptKnown(new KnownDocument(DocumentType::InvoiceReceipt, 500, 1, 'LEGACY-BK', 'FR/1', 1230, '509999999', now()), $booking);

    importPaid([[$booking, 1230]]);

    expect(PaymentAllocation::query()->count())->toBe(1)
        ->and(Commerce::dueCents($booking))->toBe(0);

    app(Billing::class)->sync($booking, retryFailed: true);
    expect(Artisan::call('commerce:recover'))->toBe(0);

    expect(InvoiceDocument::query()->count())->toBe(1);
    Event::assertNotDispatched(PayableSettled::class);
});

it('requests no receipt for an imported payment once its adopted receipt is voided', function () {
    $order = importOrder();
    $payment = importPaid([[$order, 500]]);
    importAdoptReceipt($payment, InvoiceDocument::query()->sole(), 500)->forceFill(['status' => DocumentStatus::Voided])->save();

    app(Billing::class)->sync($order, retryFailed: true);

    expect(InvoiceDocument::query()->count())->toBe(2);
});

it('requests no invoice-receipt for an imported payment once its adopted one is voided', function () {
    $order = importOrder(BillingFlow::PayFirst, DocumentType::InvoiceReceipt);
    importPaid([[$order, 1230]]);
    InvoiceDocument::query()->sole()->forceFill(['status' => DocumentStatus::Voided])->save();

    app(Billing::class)->sync($order, retryFailed: true);

    expect(InvoiceDocument::query()->count())->toBe(1);
});

it('returns the payment already imported under the same external id, whatever the order of its allocations', function () {
    $first = importOrder();
    $second = importOrder();
    $payment = importPaid([[$first, 1230], [$second, 500]]);

    // The first order owes nothing now: the external id is looked up before any check.
    $again = importPaid([[$second, 500], [$first, 1230]]);

    expect($again->id)->toBe($payment->id)
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(2);
});

it('refuses an external id imported with other allocations, or voided since', function (Closure $again) {
    $first = importOrder();
    $second = importOrder();
    $payment = importPaid([[$first, 500]]);

    importRefused(fn () => $again($payment, $first, $second));

    expect(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
})->with([
    'other cents' => [fn (Payment $payment, Order $first) => importPaid([[$first, 600]])],
    'another payable' => [fn (Payment $payment, Order $first, Order $second) => importPaid([[$second, 500]])],
    'one payable more' => [fn (Payment $payment, Order $first, Order $second) => importPaid([[$first, 500], [$second, 100]])],
    'voided since' => [function (Payment $payment, Order $first) {
        Commerce::voidPayment($payment, 'Imported by mistake');

        return importPaid([[$first, 500]]);
    }],
]);

it('refuses an import that does not fit the payable, writing nothing', function (Closure $import, string $message) {
    expect(importRefused($import)->getMessage())->toContain($message)
        ->and(Payment::query()->count())->toBe(0)
        ->and(PaymentAllocation::query()->count())->toBe(0);
})->with([
    'no invoice' => [function () {
        $order = importDraft(BillingFlow::PayFirst);
        $order->confirm();

        return importPaid([[$order, 1230]]);
    }, 'has no adopted invoice'],
    'only the invoice confirming requested' => [function () {
        $order = importDraft();
        $order->confirm();
        expect(InvoiceDocument::query()->sole()->payload)->not->toHaveKey('adopted');

        return importPaid([[$order, 500]]);
    }, 'has no adopted invoice'],
    'a draft' => [function () {
        $order = importDraft();
        importAdopt($order);

        return importPaid([[$order, 500]]);
    }, 'is a draft and cannot be paid'],
    'more than the due' => [fn () => importPaid([[importOrder(), 1231]]), 'more than the 1230 it owes'],
    'part of a circuit A due' => [fn () => importPaid([[importOrder(BillingFlow::PayFirst, DocumentType::InvoiceReceipt), 500]]), 'must be paid in full'],
    'no external id' => [fn () => importPaid([[importOrder(), 500]], ' '), 'needs its external id'],
    'an external id too long for the key' => [fn () => importPaid([[importOrder(), 500]], str_repeat('x', 249)), 'at most 248 characters'],
]);

it('refuses a payable whose adopted invoice was reissued: the new one was issued by the package', function () {
    $order = importDraft();
    $adopted = InvoiceDocument::factory()->invoice()->issued()->create([
        'invoiceable_type' => 'order',
        'invoiceable_id' => $order->id,
        'expected_total_cents' => 1230,
        'payload' => ['adopted' => ['source' => AdoptDocument::SOURCE_MOLONI, 'creditable' => true]],
    ]);

    $order->confirm();
    $reissued = Moloni::reissue($adopted);

    expect($reissued->status)->toBe(DocumentStatus::Issued)
        ->and($reissued->payload)->not->toHaveKey('adopted')
        ->and(importRefused(fn () => importPaid([[$order, 500]]))->getMessage())->toContain('has no adopted invoice');
});

it('voids an imported payment no live document depends on', function () {
    $order = importOrder();
    $payment = importPaid([[$order, 1230]]);

    Commerce::voidPayment($payment, 'Imported by mistake');

    expect($payment->voided_at)->not->toBeNull()
        ->and(Commerce::dueCents($order))->toBe(1230)
        ->and($order->refresh()->status)->toBe(OrderStatus::PendingPayment);
});

it('refuses to void an imported payment while its adopted receipt is live', function () {
    $order = importOrder();
    $payment = importPaid([[$order, 500]]);
    importAdoptReceipt($payment, InvoiceDocument::query()->sole(), 500);

    expect(importRefused(fn () => Commerce::voidPayment($payment, 'Imported by mistake'))->getMessage())->toContain('has a live receipt')
        ->and($payment->refresh()->voided_at)->toBeNull();
});

it('refuses to void a payment of a circuit B payable with a live adopted invoice-receipt', function (Closure $pay) {
    $order = importOrder(BillingFlow::InvoiceFirst, DocumentType::InvoiceReceipt);
    $payment = $pay($order);

    expect(importRefused(fn () => Commerce::voidPayment($payment, 'Wrong'))->getMessage())->toContain('has a live invoice-receipt')
        ->and($payment->refresh()->voided_at)->toBeNull()
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);
})->with([
    'imported' => [fn (Order $order) => importPaid([[$order, 1230]])],
    'recorded by hand' => [fn (Order $order) => Commerce::recordPayment([[$order, 1230]], PaymentMethod::Transfer, now())],
]);

it('refuses an external id whose key a manual payment holds', function () {
    $order = importOrder();
    $manual = Commerce::recordPayment([[$order, 500]], PaymentMethod::Transfer, now(), idempotencyKey: 'import:crm-1');

    expect(importRefused(fn () => importPaid([[$order, 500]]))->getMessage())->toContain('already belongs to another payment')
        ->and(Payment::query()->sole()->id)->toBe($manual->id);
});
