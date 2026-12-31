<?php

namespace Noop\Commerce;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Noop\Commerce\Contracts\Payable;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentSource;
use Noop\Commerce\Exceptions\CommerceException;
use Noop\Commerce\Exceptions\DocumentNotIssuable;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Models\PaymentAllocation;
use Noop\Moloni\Actions\AdoptDocument;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Invoiceable;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Throwable;

/**
 * Requests the Moloni documents a payable is missing. Paying never depends on invoicing: nothing
 * here runs inside a payment's transaction, and no exception from it reaches the payment's caller.
 * Only asking for money is refused, by assertIssuable(), when its document could not be issued.
 * The automatic paths never request a failed document again; the panel does, with $retryFailed.
 */
class Billing
{
    use DetectsConcurrencyErrors;

    public function __construct(private readonly Commerce $commerce) {}

    /**
     * Syncs the payable once the current transaction commits (at once outside one); an exception
     * is reported, never thrown.
     */
    public static function syncAfterCommit(Model&Payable $payable): void
    {
        rescue(fn () => $payable->getConnection()->afterCommit(fn () => rescue(fn () => app(self::class)->sync($payable))));
    }

    /**
     * Listener of DocumentIssued: an issued invoice lets the payments recorded before it get their
     * receipt. Runs inside Moloni's issuing job, so it never throws.
     */
    public static function invoiceIssued(DocumentIssued $event): void
    {
        rescue(function () use ($event) {
            $payable = $event->document->type === DocumentType::Invoice ? $event->document->invoiceable : null;

            if ($payable instanceof Payable) {
                self::syncAfterCommit($payable);
            }
        });
    }

    /**
     * Requests whatever document is missing for the payable. Safe to call any number of times.
     * With $retryFailed (the operator's action), a failed document counts as missing: a new invoice
     * or invoice-receipt is requested from the payable's current data, a failed receipt is sent
     * again, and a receipt cancelled in Moloni is replaced by a new one. Without it, any receipt of
     * a payment, cancelled included, counts. Exceptions propagate.
     *
     * A document of another Moloni platform counts like any other, so nothing is issued twice, but
     * nothing can be done with it here: once the rest is requested, one that something still waits
     * for is refused.
     *
     * @throws DocumentNotIssuable When nothing more can be requested until someone acts.
     */
    public function sync(Model&Payable $payable, bool $retryFailed = false): void
    {
        $payable = $payable->fresh();

        if (! $payable instanceof Payable || ! $payable instanceof Invoiceable || $payable->totalCents() <= 0) {
            return;
        }

        if ($this->settlesWithInvoiceReceipt($payable)) {
            $this->syncInvoiceReceipt($payable, $retryFailed);
        } else {
            if ($payable instanceof Order && $payable->billingFlow() === BillingFlow::InvoiceFirst) {
                $this->syncInvoice($payable, $retryFailed);
            }

            $this->syncReceipts($payable, $retryFailed);
        }

        if (($document = $this->stuckOnAnotherPlatform($payable)) !== null) {
            throw new DocumentNotIssuable(self::stuckMessage($document));
        }
    }

    /**
     * Refuses a payable whose invoice or invoice-receipt could not be issued by the configured
     * Moloni platform, or would be for another total: the platforms round VAT differently, so a
     * total fixed under one may not be what the other invoices. One that has its document already
     * must cost what that document says; a free one without a document needs none. Call it before
     * asking anyone for money.
     *
     * @throws DocumentNotIssuable
     */
    public function assertIssuable(Model&Payable $payable): void
    {
        if (! $payable instanceof Invoiceable) {
            return;
        }

        $invoice = $this->liveInvoice($payable->getMorphClass(), $payable->getKey());

        if ($invoice !== null) {
            self::assertSameTotal($payable, $invoice->expected_total_cents);
        } elseif ($payable->totalCents() > 0) {
            $this->assertNewDocumentIssuable($payable);
        }
    }

    /**
     * assertIssuable() before asking for this amount, which must also fit what the live document
     * still owes: an adopted invoice may be a cent off the payable's total, or have been settled in
     * part before the package, and an invoice-receipt, whatever its origin, was already paid. A
     * document Moloni issued for another total than expected is refused until someone replaces it.
     *
     * @throws DocumentNotIssuable
     */
    public function assertChargeable(Model&Payable $payable, int $amountCents): void
    {
        $invoice = $this->liveInvoice($payable->getMorphClass(), $payable->getKey());

        if ($invoice?->error_type === IssueDocument::TOTAL_MISMATCH) {
            throw new DocumentNotIssuable(__(':payable cannot be charged: Moloni issued :document for another total than expected. Check it in Moloni, then cancel it there and issue it again.', [
                'payable' => $payable->paymentLabel(),
                'document' => $invoice->document_number ?? $invoice->reference,
            ]));
        }

        if (! isset($invoice->payload['adopted'])) {
            $this->assertIssuable($payable);
        }

        if ($invoice !== null) {
            $this->assertOwed($payable, $invoice, $amountCents);
        }
    }

    /**
     * Refuses an amount above what the invoice owes once every payment made has its receipt.
     * Payments without one linked to it are taken off here, the others already are. So is what
     * Moloni showed settled when the invoice was adopted and no document adopted since accounts
     * for, cancelled ones included, even if an imported payment without its receipt could be it:
     * only the receipt tells. It is not adoptionGapCents(), which the receipts issued since make
     * smaller.
     *
     * The links are read once, for both the balance and which payments have a receipt, and before
     * the payments: a payment or receipt committed in between is counted once, or refuses.
     */
    private function assertOwed(Model&Payable $payable, InvoiceDocument $invoice, int $amountCents): void
    {
        $snapshot = $invoice->payload['adopted'] ?? [];
        $links = $invoice->settledBy()->with('document')->get()->filter(fn (InvoiceDocumentLink $link) => $link->document?->type->settlesDebt() === true);
        $live = $links->filter(fn (InvoiceDocumentLink $link) => $link->document?->status->isLive() === true);
        $adopted = $links->filter(fn (InvoiceDocumentLink $link) => isset($link->document?->payload['adopted']));
        $balanceCents = $invoice->type === DocumentType::Invoice ? $invoice->expected_total_cents - (int) $live->sum('amount_cents') : 0;

        [$ofPayments, $ofOthers] = $live
            ->filter(fn (InvoiceDocumentLink $link) => $link->document?->type === DocumentType::Receipt)
            ->partition(fn (InvoiceDocumentLink $link) => $link->document?->invoiceable_type === (new Payment)->getMorphClass())
            ->all();
        // A receipt adopted for anything but its payment is that of an imported one of its amount.
        $unowned = $ofOthers->intersect($adopted)->pluck('amount_cents');

        $waitingCents = (int) PaymentAllocation::query()
            ->where('payable_type', $payable->getMorphClass())
            ->where('payable_id', $payable->getKey())
            ->whereNotIn('payment_id', $ofPayments->pluck('document.invoiceable_id'))
            ->whereHas('payment', fn ($payment) => $payment->whereNull('voided_at'))
            ->with('payment')
            ->get()
            ->reject(function (PaymentAllocation $allocation) use ($unowned) {
                $receipt = $allocation->payment?->source === PaymentSource::Import ? $unowned->search($allocation->amount_cents, true) : false;

                if ($receipt !== false) {
                    $unowned->forget($receipt);
                }

                return $receipt !== false;
            })
            ->sum('amount_cents');

        // One issued after the adoption is not in what Moloni showed then, when it said which were.
        $shownIds = $snapshot['reverse_document_ids'] ?? [];
        $shownCents = (int) $adopted->filter(fn (InvoiceDocumentLink $link) => $shownIds === [] || in_array($link->document?->document_id, $shownIds))->sum('amount_cents');
        $unrecordedCents = max(0, ($snapshot['reconciled_cents'] ?? 0) - $shownCents);
        $owedCents = max(0, $balanceCents - $waitingCents - $unrecordedCents);

        if ($amountCents <= $owedCents) {
            return;
        }

        $values = [
            'payable' => $payable->paymentLabel(),
            'amount' => number_format($amountCents / 100, 2, '.', ''),
            'owed' => number_format($owedCents / 100, 2, '.', ''),
        ];

        throw new DocumentNotIssuable($unrecordedCents > 0 && $invoice->type === DocumentType::Invoice
            ? __(':payable cannot be charged :amount, only :owed: Moloni shows :settled settled on :document by documents not adopted here. Adopt its credit notes, and import its payments and adopt their receipts.', [
                ...$values,
                'settled' => number_format($unrecordedCents / 100, 2, '.', ''),
                'document' => $invoice->document_number ?? $invoice->reference,
            ])
            : __(':payable cannot be charged :amount: its Moloni document only has :owed left to pay.', $values));
    }

    /**
     * The same for a document that is always a new one (a pro-forma), whatever the payable has.
     *
     * @throws DocumentNotIssuable
     */
    public function assertNewDocumentIssuable(Model&Payable&Invoiceable $payable): void
    {
        try {
            $data = $payable->toInvoiceData();
            app(Platform::class)->assertRequestable(Moloni::referenceFor($payable), $data);
        } catch (MoloniException|CommerceException|InvalidArgumentException $e) {
            throw new DocumentNotIssuable(__(':payable cannot be invoiced: :reason', ['payable' => $payable->paymentLabel(), 'reason' => $e->getMessage()]), previous: $e);
        } catch (Throwable $e) {
            // Whoever owns the transaction must see it as it is, to run it again.
            if ($this->causedByConcurrencyError($e)) {
                throw $e;
            }

            // The host's toInvoiceData() may throw anything, SQL included: only for the log.
            throw new DocumentNotIssuable(__(':payable cannot be invoiced: its invoice data could not be read.', ['payable' => $payable->paymentLabel()]), previous: $e);
        }

        self::assertSameTotal($payable, $data->totalCents());
    }

    /**
     * @throws DocumentNotIssuable
     */
    public static function assertSameTotal(Payable $payable, int $invoicedCents): void
    {
        if ($invoicedCents !== $payable->totalCents()) {
            throw new DocumentNotIssuable(__(':payable has a total of :total, but its Moloni document has :invoiced.', [
                'payable' => $payable->paymentLabel(),
                'total' => number_format($payable->totalCents() / 100, 2, '.', ''),
                'invoiced' => number_format($invoicedCents / 100, 2, '.', ''),
            ]));
        }
    }

    /**
     * The document of another Moloni platform that something of the payable waits for in vain: an
     * unconfirmed one, which is never confirmed here, or an issued invoice whose payment has no
     * receipt, which can only be issued there.
     */
    public function stuckOnAnotherPlatform(Model&Payable $payable): ?InvoiceDocument
    {
        $invoice = $this->liveInvoice($payable->getMorphClass(), $payable->getKey());

        if ($invoice?->status === DocumentStatus::Unknown && ! self::onPlatform($invoice)) {
            return $invoice;
        }

        if ($this->settlesWithInvoiceReceipt($payable)) {
            return null;
        }

        foreach ($this->paymentsToReceipt($payable) as $payment) {
            $receipt = InvoiceDocument::query()
                ->where('type', DocumentType::Receipt)
                ->whereIn('status', DocumentStatus::live())
                ->where('invoiceable_type', $payment->getMorphClass())
                ->where('invoiceable_id', $payment->getKey())
                ->first();

            if ($receipt !== null) {
                if ($receipt->status === DocumentStatus::Unknown && ! self::onPlatform($receipt)) {
                    return $receipt;
                }

                continue;
            }

            foreach ($payment->allocations()->orderBy('id')->get() as $allocation) {
                $invoice = $this->liveInvoice($allocation->payable_type, $allocation->payable_id);

                if ($invoice?->type === DocumentType::Invoice && $invoice->status === DocumentStatus::Issued && ! self::onPlatform($invoice)) {
                    return $invoice;
                }
            }
        }

        return null;
    }

    public static function stuckMessage(InvoiceDocument $document): string
    {
        return __('The document :document belongs to another Moloni platform: what is missing must be dealt with there.', [
            'document' => $document->document_number ?? $document->reference,
        ]);
    }

    /**
     * Whether the document belongs to the configured Moloni platform, the only one it can be acted on in.
     */
    public static function onPlatform(InvoiceDocument $document): bool
    {
        return $document->recordedPlatform() === app(Platform::class)->key();
    }

    /**
     * Circuit A, unless the payable already has an ordinary invoice (adopted, or converted from a
     * pro-forma): what pays that one gets a receipt, as in circuit B.
     */
    private function settlesWithInvoiceReceipt(Model&Payable $payable): bool
    {
        return $payable->billingFlow() === BillingFlow::PayFirst
            && $this->liveInvoice($payable->getMorphClass(), $payable->getKey())?->type !== DocumentType::Invoice;
    }

    /**
     * Circuit B, the package's order only: a confirmed order without any invoice gets one.
     */
    private function syncInvoice(Order $order, bool $retryFailed): void
    {
        $confirmed = in_array($order->status, [OrderStatus::PendingPayment, OrderStatus::PartiallyPaid, OrderStatus::Paid], true);

        if ($confirmed && ! $this->hasInvoice($order, $retryFailed)) {
            // Moloni invoices whatever the lines add up to now, without knowing the order's total.
            $this->assertIssuable($order);
            $document = Moloni::invoice($order, $order->payment_terms_days);
            // Moloni read toInvoiceData() again. The document stays, whatever its total.
            self::assertSameTotal($order, $document->expected_total_cents);
        }
    }

    /**
     * Circuit A: a paid payable without an invoice gets an invoice-receipt for its payment.
     */
    private function syncInvoiceReceipt(Model&Payable&Invoiceable $payable, bool $retryFailed): void
    {
        if ($this->commerce->dueCents($payable) !== 0 || $this->hasInvoice($payable, true)) {
            return;
        }

        // Circuit A takes one payment of the whole due.
        $allocation = PaymentAllocation::query()
            ->where('payable_type', $payable->getMorphClass())
            ->where('payable_id', $payable->getKey())
            ->whereHas('payment', fn ($payment) => $payment->whereNull('voided_at'))
            ->sole();

        // An imported payment settled an adopted document; none is ever requested for it.
        if ($allocation->payment?->source === PaymentSource::Import) {
            return;
        }

        if ($this->hasInvoiceReceipt($payable, $allocation, $retryFailed)) {
            return;
        }

        $this->assertIssuable($payable);
        $document = null;
        $this->whileLocked($allocation->payment_id, function (Payment $payment) use ($payable, $allocation, $retryFailed, &$document) {
            if (! $this->hasInvoiceReceipt($payable, $allocation, $retryFailed)) {
                $document = Moloni::invoiceReceipt($payable, new PaymentData($payment->method->value, $payment->paid_at, $allocation->amount_cents));
            }
        });

        // As in syncInvoice(), and outside the lock: throwing in its transaction would undo the document.
        if ($document !== null) {
            self::assertSameTotal($payable, $document->expected_total_cents);
        }
    }

    /**
     * A live invoice or invoice-receipt or, unless retrying failed documents, one in any status
     * created since the current payment was allocated (a failed one waits for the panel). One left
     * by an earlier, voided payment does not count. Same-second rows count: timestamps have
     * one-second precision.
     */
    private function hasInvoiceReceipt(Model $payable, PaymentAllocation $allocation, bool $retryFailed): bool
    {
        return InvoiceDocument::query()
            ->whereIn('type', [DocumentType::Invoice, DocumentType::InvoiceReceipt])
            ->where('invoiceable_type', $payable->getMorphClass())
            ->where('invoiceable_id', $payable->getKey())
            ->where(fn ($query) => $query
                ->whereIn('status', DocumentStatus::live())
                ->when(! $retryFailed, fn ($query) => $query->orWhere('created_at', '>=', $allocation->created_at)))
            ->exists();
    }

    /**
     * Each payment to an invoiced payable gets one receipt, once every invoice it pays is issued.
     */
    private function syncReceipts(Model&Payable $payable, bool $retryFailed): void
    {
        foreach ($this->paymentsToReceipt($payable) as $payment) {
            if ($this->hasReceipt($payment, $retryFailed) || ($invoices = $this->issuedInvoices($payment)) === null) {
                continue;
            }

            // Moloni always refuses it: the application records that receipt, too. Asked for by the
            // operator, the refusal says why.
            if (! $retryFailed && $payable->billingFlow() === BillingFlow::PayFirst && AdoptDocument::isKnown($invoices[0][0])) {
                continue;
            }

            $this->whileLocked($payment->id, function (Payment $payment) use ($invoices, $retryFailed) {
                if (! $this->hasReceipt($payment, $retryFailed)) {
                    $cents = array_sum(array_column($invoices, 1));
                    Moloni::receipt($payment, $invoices, new PaymentData($payment->method->value, $payment->paid_at, $cents), $this->receiptKey($payment, array_column($invoices, 0)));
                }
            });
        }
    }

    /**
     * @return Collection<int, Payment>
     */
    private function paymentsToReceipt(Model&Payable $payable): Collection
    {
        return Payment::query()
            ->whereNull('voided_at')
            // An imported payment's receipt is adopted, never requested.
            ->where('source', '!=', PaymentSource::Import)
            ->whereHas('allocations', fn ($allocation) => $allocation
                ->where('payable_type', $payable->getMorphClass())
                ->where('payable_id', $payable->getKey()))
            ->orderBy('id')
            ->get();
    }

    /**
     * The same key returns a failed receipt and sends it again. Each receipt cancelled in Moloni
     * moves the key on, so a replacement is a new receipt. Each platform has its own keys (classic
     * the original ones): a receipt that failed on another cannot be sent again. One that failed on
     * invoices replaced since cannot either: those that replaced them have their own key. Call under
     * the payment's lock, once it has no live receipt: what is read here is stable there.
     *
     * @param  list<InvoiceDocument>  $invoices  What the receipt is to settle.
     */
    private function receiptKey(Payment $payment, array $invoices): string
    {
        $platform = app(Platform::class)->key();
        $key = $platform === ClassicPlatform::KEY ? "payment-{$payment->id}" : "payment-{$payment->id}-{$platform}";
        $voided = InvoiceDocument::query()
            ->where('platform', $platform)
            ->where('type', DocumentType::Receipt)
            ->where('invoiceable_type', $payment->getMorphClass())
            ->where('invoiceable_id', $payment->getKey())
            ->where('status', DocumentStatus::Voided)
            ->count();

        $key = $voided === 0 ? $key : "{$key}-{$voided}";
        $failed = InvoiceDocument::query()
            ->where('operation_key', InvoiceDocument::operationKey(DocumentType::Receipt, $payment, $key))
            ->where('status', DocumentStatus::Failed)
            ->first();
        $ids = array_column($invoices, 'id');
        sort($ids);

        if ($failed === null || $failed->links()->orderBy('associated_document_id')->pluck('associated_document_id')->all() === $ids) {
            return $key;
        }

        // Hashed: a receipt may settle more invoices than a key has room for.
        return $key.'-'.md5(implode(',', $ids));
    }

    /**
     * The payment's allocations as receipt allocations, summed per invoice, or null while any
     * payable it paid has no issued invoice on the configured platform.
     *
     * @return list<array{0: InvoiceDocument, 1: int}>|null
     */
    private function issuedInvoices(Payment $payment): ?array
    {
        $invoices = [];

        foreach ($payment->allocations()->orderBy('id')->get() as $allocation) {
            $invoice = $this->liveInvoice($allocation->payable_type, $allocation->payable_id);

            if ($invoice === null || $invoice->type !== DocumentType::Invoice || $invoice->status !== DocumentStatus::Issued || ! self::onPlatform($invoice)) {
                return null;
            }

            $invoices[$invoice->id] ??= [$invoice, 0];
            $invoices[$invoice->id][1] += $allocation->amount_cents;
        }

        return array_values($invoices);
    }

    /**
     * The payable's live invoice or invoice-receipt (the one that holds its active_key), whatever
     * its platform.
     */
    private function liveInvoice(string $payableType, int|string $payableId): ?InvoiceDocument
    {
        return InvoiceDocument::query()
            ->whereIn('type', [DocumentType::Invoice, DocumentType::InvoiceReceipt])
            ->whereIn('status', DocumentStatus::live())
            ->where('invoiceable_type', $payableType)
            ->where('invoiceable_id', $payableId)
            ->first();
    }

    /**
     * Requests a document for a payment while its row is locked, so it cannot be voided meanwhile:
     * voidPayment() takes the same lock before it looks for documents. One document per transaction,
     * kept short; Moloni only records a pending row here and queues its job after the commit.
     *
     * @param  Closure(Payment): void  $request
     */
    private function whileLocked(int $paymentId, Closure $request): void
    {
        $connection = (new Payment)->getConnection();

        $connection->transaction(function () use ($paymentId, $request) {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if ($payment->voided_at === null) {
                $request($payment);
            }
        }, $connection->transactionLevel() === 0 ? 3 : 1);
    }

    /**
     * Any invoice or invoice-receipt, in any status (a failed one waits for the panel), or only a
     * live one when retrying failed documents.
     */
    private function hasInvoice(Model $payable, bool $liveOnly): bool
    {
        return $this->documentExists([DocumentType::Invoice, DocumentType::InvoiceReceipt], $payable, $liveOnly);
    }

    /**
     * Any receipt of the payment, in any status (a failed one waits for the panel), or only a live
     * one when retrying failed documents.
     */
    private function hasReceipt(Payment $payment, bool $liveOnly): bool
    {
        return $this->documentExists([DocumentType::Receipt], $payment, $liveOnly);
    }

    /**
     * @param  list<DocumentType>  $types
     */
    private function documentExists(array $types, Model $invoiceable, bool $liveOnly): bool
    {
        return InvoiceDocument::query()
            ->whereIn('type', $types)
            ->where('invoiceable_type', $invoiceable->getMorphClass())
            ->where('invoiceable_id', $invoiceable->getKey())
            ->when($liveOnly, fn ($query) => $query->whereIn('status', DocumentStatus::live()))
            ->exists();
    }
}
