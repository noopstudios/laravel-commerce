<?php

namespace Noop\Commerce;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Noop\Commerce\Contracts\Payable;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Enums\PaymentSource;
use Noop\Commerce\Eupago\EupagoBridge;
use Noop\Commerce\Events\PayableSettled;
use Noop\Commerce\Exceptions\CommerceException;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Models\PaymentAllocation;
use Noop\Moloni\Actions\RequestReceipt;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Models\InvoiceDocument;

class Commerce
{
    public static bool $ignoreOrderMigrations = false;

    /**
     * Skip the orders and order_items migrations, for hosts that own those tables.
     */
    public static function ignoreOrderMigrations(): void
    {
        static::$ignoreOrderMigrations = true;
    }

    /**
     * The order model the host configured (commerce.models.order).
     *
     * @return class-string<Order>
     */
    public static function orderModel(): string
    {
        /** @var class-string<Order> */
        return config('commerce.models.order');
    }

    /**
     * What the payable still owes: its total minus the allocations of payments not voided and what
     * live credit notes take off its invoices, never below zero. A plain read, for display.
     */
    public function dueCents(Model&Payable $payable): int
    {
        return $this->due($payable, false);
    }

    /**
     * Records a manual payment, fully allocated to the given payables. The same idempotency key
     * returns the payment already recorded.
     *
     * @param  array<array{0: Model&Payable, 1: int}>  $allocations  Payable, cents.
     */
    public function recordPayment(
        array $allocations,
        PaymentMethod $method,
        CarbonInterface $paidAt,
        ?Model $recordedBy = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Payment {
        $allocations = array_values($allocations);
        $idempotencyKey ??= (string) Str::ulid();

        if ($allocations === []) {
            throw new CommerceException('A payment needs at least one payable.');
        }

        if (count($allocations) > RequestReceipt::MAX_INVOICES) {
            throw new CommerceException('A payment can cover at most '.RequestReceipt::MAX_INVOICES.' payables.');
        }

        // Before the payment row is inserted: a negative amount would fail there as a range error.
        foreach ($allocations as [$payable, $cents]) {
            if ($cents <= 0) {
                throw new CommerceException("The amount for {$payable->paymentLabel()} must be greater than zero.");
            }
        }

        $payables = array_column($allocations, 0);
        $requestedCents = array_sum(array_column($allocations, 1));

        if (($existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first()) !== null) {
            return $this->replayed($existing, $requestedCents, $payables);
        }

        try {
            $payment = $this->insertPayment($allocations, [
                'source' => PaymentSource::Manual,
                'method' => $method,
                'idempotency_key' => $idempotencyKey,
                'paid_at' => $paidAt,
                'recorded_by_id' => $recordedBy?->getKey(),
                'notes' => $notes,
            ], function (array $locked) use ($allocations) {
                foreach ($locked as $i => $payable) {
                    if (! $payable->canReceivePayment()) {
                        throw new CommerceException("{$payable->paymentLabel()} cannot receive a payment now.");
                    }

                    $this->assertPayable($payable, $allocations[$i][1], $this->due($payable, true), count($locked));
                }

                if (count($locked) > 1) {
                    $this->assertJointReceipt($locked);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->replayed($this->committedFirst($idempotencyKey, $e), $requestedCents, $payables);
        }

        $this->refresh($payables);

        // One receipt per payment: the first sync requests it, the others find it.
        foreach ($payables as $payable) {
            Billing::syncAfterCommit($payable);
        }

        return $payment;
    }

    /**
     * Records a payment made before the package (a historical one, imported from another system),
     * fully allocated to payables whose invoice or invoice-receipt was adopted from Moloni. Import
     * in this order: adopt each payable's invoice or invoice-receipt (Moloni::adopt()), import the
     * payment, then adopt its receipt with the payment as invoiceable
     * (Moloni::adopt(DocumentType::Receipt, $id, $payment)). The package's Order is adopted while
     * still a draft and confirmed before the import: confirming one without an invoice requests one
     * in circuit B.
     *
     * The package never requests a Moloni document for an imported payment, now or later, and
     * PayableSettled is not fired for it (as adopting never fires DocumentIssued); onDueChanged()
     * runs as usual. The payable's state does not matter (canReceivePayment() is not asked) unless
     * it is a draft Order, which is refused; its amount must fit its due and, in circuit A, be the
     * whole due of a single payable.
     *
     * The same $externalId returns the payment already imported, checked first, so a re-run finds it
     * even though the payables owe nothing now; only when it was imported with the same allocations
     * (in any order) and is not voided: a voided import is refused, never brought back. Makes no
     * external call, so it may run inside a host transaction.
     *
     * @param  array<array{0: Model&Payable, 1: int}>  $allocations  Payable, cents.
     */
    public function importPayment(array $allocations, PaymentMethod $method, CarbonInterface $paidAt, string $externalId, ?string $notes = null): Payment
    {
        $allocations = array_values($allocations);
        $externalId = trim($externalId);

        if ($externalId === '') {
            throw new CommerceException('An imported payment needs its external id.');
        }

        // idempotency_key is a 255-character column and the key is prefixed with "import:".
        if (mb_strlen($externalId) > 248) {
            throw new CommerceException('The external id of an imported payment is at most 248 characters.');
        }

        if ($allocations === []) {
            throw new CommerceException('A payment needs at least one payable.');
        }

        foreach ($allocations as [$payable, $cents]) {
            if ($cents <= 0) {
                throw new CommerceException("The amount for {$payable->paymentLabel()} must be greater than zero.");
            }
        }

        $idempotencyKey = "import:{$externalId}";

        if (($existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first()) !== null) {
            return $this->replayedImport($existing, $externalId, $allocations);
        }

        try {
            $payment = $this->insertPayment($allocations, [
                'source' => PaymentSource::Import,
                'method' => $method,
                'external_id' => $externalId,
                'idempotency_key' => $idempotencyKey,
                'paid_at' => $paidAt,
                'notes' => $notes,
            ], function (array $locked) use ($allocations) {
                foreach ($locked as $i => $payable) {
                    if ($payable instanceof Order && $payable->status === OrderStatus::Draft) {
                        throw new CommerceException("Order {$payable->number} is a draft and cannot be paid.");
                    }

                    // Payment rows before documents, as Billing and voidPayment() lock them: no deadlock.
                    $due = $this->due($payable, true);
                    $this->assertAdopted($payable);
                    $this->assertPayable($payable, $allocations[$i][1], $due, count($locked));
                }
            }, settledEvent: false, afterAllocation: function (array $locked) use ($paidAt) {
                // onDueChanged() stamps now(); an imported payment keeps its own date.
                foreach ($locked as $payable) {
                    if ($payable instanceof Order && $payable->status === OrderStatus::Paid) {
                        $payable->forceFill(['paid_at' => $paidAt])->save();
                    }
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->replayedImport($this->committedFirst($idempotencyKey, $e), $externalId, $allocations);
        }

        $this->refresh(array_column($allocations, 0));

        return $payment;
    }

    /**
     * Requests a Multibanco reference for the due (or part of it in circuit B). Call it outside any
     * database transaction; EuPago's exception passes through. $expiresOn is a date (time and timezone
     * ignored): the reference is valid until the end of that day in Lisbon; null uses EuPago's default
     * validity (none, and a null expires_at, when that is null too); a past day is refused. A valid
     * pending reference of the same amount comes back unchanged, with its own validity (read its
     * expires_at), except that a request without a deadline only takes one without a deadline.
     *
     * @return Model The pending EuPago payment attempt.
     */
    public function multibanco(Model&Payable $payable, ?int $amountCents = null, ?CarbonInterface $expiresOn = null): Model
    {
        return app(EupagoBridge::class)->multibanco($payable, $amountCents, $expiresOn);
    }

    /**
     * Sends an MB WAY request for the due (or part of it in circuit B). Call it outside any database
     * transaction; EuPago's exception passes through.
     *
     * @return Model The pending EuPago payment attempt.
     */
    public function mbway(Model&Payable $payable, #[\SensitiveParameter] string $phone, ?int $amountCents = null): Model
    {
        return app(EupagoBridge::class)->mbway($payable, $phone, $amountCents);
    }

    /**
     * Applies a payment under review to one payable, once: the administrator's decision. Reopens an
     * expired or cancelled order. The amount defaults to the payment, up to the due. When part of the
     * payment is left, it stays under review until resolveReview() (the rest is handled elsewhere).
     */
    public function allocate(Payment $payment, Model&Payable $payable, ?int $amountCents = null): PaymentAllocation
    {
        $connection = $payable->getConnection();
        $allocation = $connection->transaction(function () use ($payment, $payable, $amountCents) {
            [$locked] = $this->lockPayables([$payable]);
            $current = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $current->needs_review || $current->voided_at !== null) {
                throw new CommerceException("Payment {$current->id} is not under review.");
            }

            if ($locked instanceof Order && $locked->status === OrderStatus::Draft) {
                throw new CommerceException("Order {$locked->number} is a draft and cannot be paid.");
            }

            // One payable, once: a receipt settles it, and none would cover a payment spread further.
            if ($current->allocations()->lockForUpdate()->first() !== null) {
                throw new CommerceException("Payment {$current->id} is already allocated.");
            }

            $due = $this->due($locked, true);
            $amountCents ??= min($current->amount_cents, $due);

            if ($amountCents > $current->amount_cents) {
                throw new CommerceException("Payment {$current->id} is only {$current->amount_cents} cents.");
            }

            $this->assertPayable($locked, $amountCents, $due, 1);

            $allocation = $this->allocateLocked($current, $locked, $amountCents);

            if ($amountCents === $current->amount_cents) {
                $current->forceFill(['needs_review' => false])->save();
            }

            return $allocation;
        }, self::attempts($connection));

        $this->refresh([$payable]);
        $payment->refresh();

        Billing::syncAfterCommit($payable);

        return $allocation;
    }

    /**
     * Takes a payment out of review without allocating it (refunded, handled elsewhere).
     */
    public function resolveReview(Payment $payment, string $note): void
    {
        $payment->getConnection()->transaction(function () use ($payment, $note) {
            $current = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $current->needs_review) {
                throw new CommerceException("Payment {$current->id} is not under review.");
            }

            $current->forceFill([
                'needs_review' => false,
                'notes' => $current->notes === null ? $note : $current->notes."\n".$note,
            ])->save();
        });

        $payment->refresh();
    }

    /**
     * Voids a payment recorded by hand or imported that no live document depends on; the payables
     * it paid owe it again.
     */
    public function voidPayment(Payment $payment, string $reason, ?Model $by = null): void
    {
        // Safe to read before the locks: only allocate() adds allocations, and never to a manual or imported payment.
        /** @var list<Model&Payable> $payables */
        $payables = $payment->allocations()->with('payable')->get()
            ->map(fn (PaymentAllocation $allocation) => $allocation->payable)
            ->filter(fn (?Model $payable) => $payable instanceof Payable)
            ->values()->all();

        $connection = $payment->getConnection();
        $connection->transaction(function () use ($payment, $payables, $reason, $by) {
            $locked = $this->lockPayables($payables);
            $current = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($current->source, [PaymentSource::Manual, PaymentSource::Import], true)) {
                throw new CommerceException("Payment {$current->id} was neither recorded by hand nor imported and cannot be voided.");
            }

            if ($current->voided_at !== null) {
                throw new CommerceException("Payment {$current->id} is already voided.");
            }

            $this->assertNoLiveDocument($current, $locked);

            $current->forceFill([
                'voided_at' => now(),
                'voided_by_id' => $by?->getKey(),
                'void_reason' => $reason,
            ])->save();

            foreach ($locked as $payable) {
                $payable->onDueChanged($this->due($payable, true));
            }
        }, self::attempts($connection));

        $payment->refresh();
    }

    /**
     * Locks the payables in (morph type, id) order and re-reads them. Call inside a transaction.
     *
     * @internal
     *
     * @param  list<Model&Payable>  $payables
     * @return list<Model&Payable> The locked instances, in the order given.
     */
    public function lockPayables(array $payables): array
    {
        $keys = array_map(fn (Model $payable) => [$payable->getMorphClass(), $payable->getKey()], $payables);

        if (count(array_unique(array_map('serialize', $keys))) !== count($keys)) {
            throw new CommerceException('A payable appears more than once in the payment.');
        }

        $order = array_keys($keys);
        usort($order, fn (int $a, int $b) => $keys[$a] <=> $keys[$b]);

        $locked = [];

        foreach ($order as $i) {
            $locked[$i] = $payables[$i]->newQuery()->whereKey($payables[$i]->getKey())->lockForUpdate()->firstOrFail();
        }

        ksort($locked);

        /** @var list<Model&Payable> */
        return array_values($locked);
    }

    /**
     * Allocates part of a payment to a locked payable whose due was checked under the lock, then
     * tells the payable its new due. Call inside the transaction that locked it. Without
     * $settledEvent (an imported payment), PayableSettled is not fired.
     *
     * @internal
     */
    public function allocateLocked(Payment $payment, Model&Payable $payable, int $amountCents, bool $settledEvent = true): PaymentAllocation
    {
        $allocation = new PaymentAllocation(['amount_cents' => $amountCents]);
        $allocation->payment()->associate($payment);
        $allocation->payable()->associate($payable);
        $allocation->save();

        $due = $this->due($payable, true);
        $payable->onDueChanged($due);

        if ($due === 0 && $settledEvent) {
            event(new PayableSettled($payable));
        }

        return $allocation;
    }

    /**
     * With $forUpdate, the rows are read with locking reads (and summed here: PostgreSQL refuses
     * FOR UPDATE on an aggregate), so a transaction whose snapshot predates the payable lock still
     * sees what others committed while it waited.
     *
     * @internal
     */
    public function due(Model&Payable $payable, bool $forUpdate): int
    {
        $allocated = $payable->getConnection()->table('payment_allocations as a')
            ->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->where('a.payable_type', $payable->getMorphClass())
            ->where('a.payable_id', $payable->getKey())
            ->whereNull('p.voided_at')
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->pluck('a.amount_cents');

        $live = array_map(fn (DocumentStatus $status) => $status->value, DocumentStatus::live());
        $credited = (new InvoiceDocument)->getConnection()->table('invoice_document_links as l')
            ->join('invoice_documents as c', 'c.id', '=', 'l.document_id')
            ->join('invoice_documents as i', 'i.id', '=', 'l.associated_document_id')
            ->where('c.type', DocumentType::CreditNote->value)
            ->whereIn('c.status', $live)
            ->whereIn('i.status', $live)
            ->where('i.invoiceable_type', $payable->getMorphClass())
            ->where('i.invoiceable_id', $payable->getKey())
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->pluck('l.amount_cents');

        return max(0, $payable->totalCents() - (int) $allocated->sum() - (int) $credited->sum());
    }

    /**
     * Inserts the payment and allocates it under the payables' locks. The row is inserted before
     * $check runs, as Moloni does: a call with the same key that committed while this one waited for
     * the locks fails here on the unique key, and a locking read of a missing key (a gap lock) is
     * never taken.
     *
     * @param  list<array{0: Model&Payable, 1: int}>  $allocations
     * @param  array<string, mixed>  $attributes
     * @param  Closure(list<Model&Payable>): void  $check  Gets the locked payables, in the order given.
     * @param  (Closure(list<Model&Payable>): void)|null  $afterAllocation  Same payables, once allocated, in the same transaction.
     *
     * @throws UniqueConstraintViolationException When a payment with the same key committed first.
     */
    private function insertPayment(array $allocations, array $attributes, Closure $check, bool $settledEvent = true, ?Closure $afterAllocation = null): Payment
    {
        $payables = array_column($allocations, 0);
        $connection = $payables[0]->getConnection();

        return $connection->transaction(function () use ($allocations, $payables, $attributes, $check, $settledEvent, $afterAllocation) {
            $locked = $this->lockPayables($payables);

            $payment = new Payment([
                ...$attributes,
                'currency' => $locked[0]->currency(),
                'amount_cents' => array_sum(array_column($allocations, 1)),
            ]);
            $payment->payable()->associate($locked[0]);
            $payment->save();

            $check($locked);

            foreach ($locked as $i => $payable) {
                $this->allocateLocked($payment, $payable, $allocations[$i][1], $settledEvent);
            }

            $afterAllocation?->__invoke($locked);

            return $payment;
        }, self::attempts($connection));
    }

    /**
     * The payment a call with the same key committed first; a locking read sees it under any snapshot.
     */
    private function committedFirst(string $idempotencyKey, UniqueConstraintViolationException $e): Payment
    {
        return Payment::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first() ?? throw $e;
    }

    /**
     * A repeated external id stands for the same import only: an imported payment, not voided, with
     * the same allocations (payable and cents), in any order.
     *
     * @param  list<array{0: Model&Payable, 1: int}>  $allocations  The caller's.
     */
    private function replayedImport(Payment $existing, string $externalId, array $allocations): Payment
    {
        if ($existing->source !== PaymentSource::Import) {
            throw new CommerceException("The payment key {$existing->idempotency_key} already belongs to another payment.");
        }

        if ($existing->voided_at !== null) {
            throw new CommerceException("The payment imported as {$externalId} was voided and cannot be imported again.");
        }

        $requested = array_map(fn (array $allocation) => [$allocation[0]->getMorphClass(), (string) $allocation[0]->getKey(), (int) $allocation[1]], $allocations);
        // A locking read: under a host transaction's older snapshot (REPEATABLE READ) a plain read
        // would miss the allocations of a payment committed while this call waited.
        $recorded = $existing->allocations()->lockForUpdate()->get()
            ->map(fn (PaymentAllocation $allocation) => [$allocation->payable_type, (string) $allocation->payable_id, $allocation->amount_cents])
            ->all();
        sort($requested);
        sort($recorded);

        if ($requested !== $recorded) {
            throw new CommerceException("The payment imported as {$externalId} has other allocations.");
        }

        $this->refresh(array_column($allocations, 0));

        return $existing;
    }

    /**
     * The payable's live document is an invoice or invoice-receipt adopted from Moloni: an imported
     * payment pays a document issued before the package. Call under the payable's lock.
     */
    private function assertAdopted(Model&Payable $payable): void
    {
        $document = InvoiceDocument::query()->where('active_key', InvoiceDocument::activeKeyFor($payable))->lockForUpdate()->first();

        $adopted = $document !== null
            && in_array($document->type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true)
            && $document->status === DocumentStatus::Issued
            && isset($document->payload['adopted']);

        if (! $adopted) {
            throw new CommerceException("{$payable->paymentLabel()} has no adopted invoice: adopt it first.");
        }
    }

    /**
     * A repeated idempotency key stands for the same request only: a payment recorded by hand, still
     * valid, for the same total.
     *
     * @param  list<Model&Payable>  $payables  The caller's instances.
     */
    private function replayed(Payment $existing, int $requestedCents, array $payables): Payment
    {
        if ($existing->voided_at !== null || $existing->source !== PaymentSource::Manual || $existing->amount_cents !== $requestedCents) {
            throw new CommerceException("The payment key {$existing->idempotency_key} already belongs to another payment; use a new key.");
        }

        $this->refresh($payables);

        return $existing;
    }

    /**
     * The amount rules shared by recordPayment() and allocate().
     */
    private function assertPayable(Model&Payable $payable, int $amountCents, int $dueCents, int $payables): void
    {
        $label = $payable->paymentLabel();

        if ($amountCents <= 0) {
            throw new CommerceException("The amount for {$label} must be greater than zero.");
        }

        if ($amountCents > $dueCents) {
            throw new CommerceException("The amount of {$amountCents} cents for {$label} is more than the {$dueCents} it owes.");
        }

        if ($payable->billingFlow() === BillingFlow::PayFirst && $payables > 1) {
            throw new CommerceException("{$label} is paid before it is invoiced and cannot share a payment.");
        }

        if ($payable->billingFlow() === BillingFlow::PayFirst && $amountCents !== $dueCents) {
            throw new CommerceException("{$label} must be paid in full: {$dueCents} cents.");
        }
    }

    /**
     * One receipt will settle every invoice: each issued on the configured Moloni platform, all of
     * the same Moloni customer (its ids mean nothing on another platform), never a final consumer.
     *
     * @param  list<Model&Payable>  $payables  Locked.
     */
    private function assertJointReceipt(array $payables): void
    {
        $customers = [];

        foreach ($payables as $payable) {
            $label = $payable->paymentLabel();
            $invoice = InvoiceDocument::query()->where('active_key', InvoiceDocument::activeKeyFor($payable))->first();

            if ($invoice === null || $invoice->type !== DocumentType::Invoice || $invoice->status !== DocumentStatus::Issued) {
                throw new CommerceException("{$label} has no issued invoice to settle.");
            }

            if (! Billing::onPlatform($invoice)) {
                throw new CommerceException("{$label} was invoiced on another Moloni platform and cannot share a receipt.");
            }

            if ($invoice->customer_vat === null) {
                throw new CommerceException("{$label} was invoiced to a final consumer and cannot share a receipt.");
            }

            $customers[$invoice->customer_id] = true;
        }

        if (count($customers) !== 1) {
            throw new CommerceException('The payables of one payment must be invoiced to the same Moloni customer.');
        }
    }

    /**
     * Refuses a void while a live receipt of the payment, or a live invoice-receipt of a payable it
     * paid (in either circuit: an adopted one may settle a circuit B payable), exists or may come
     * to exist in Moloni.
     *
     * @param  list<Model&Payable>  $payables  Locked.
     */
    private function assertNoLiveDocument(Payment $payment, array $payables): void
    {
        $live = fn (DocumentType $type, Model $invoiceable) => InvoiceDocument::query()
            ->where('type', $type)
            ->whereIn('status', DocumentStatus::live())
            ->where('invoiceable_type', $invoiceable->getMorphClass())
            ->where('invoiceable_id', $invoiceable->getKey())
            // A locking read: under a host transaction's older snapshot a plain read could miss a
            // document Billing committed while this waited for the payment lock.
            ->lockForUpdate()
            ->first() !== null;

        if ($live(DocumentType::Receipt, $payment)) {
            throw new CommerceException("Payment {$payment->id} has a live receipt.");
        }

        foreach ($payables as $payable) {
            if ($live(DocumentType::InvoiceReceipt, $payable)) {
                throw new CommerceException("{$payable->paymentLabel()} has a live invoice-receipt.");
            }
        }
    }

    /**
     * The locking reads can deadlock on InnoDB gap locks, even between unrelated payables: retried
     * when the package owns the outermost transaction; inside a host transaction the deadlock
     * propagates, since the database already rolled that transaction back.
     *
     * @return positive-int
     */
    private static function attempts(ConnectionInterface $connection): int
    {
        return $connection->transactionLevel() === 0 ? 3 : 1;
    }

    /**
     * Brings the caller's instances up to date after the transaction committed.
     *
     * @param  array<Model>  $payables
     */
    private function refresh(array $payables): void
    {
        foreach ($payables as $payable) {
            $payable->refresh();
        }
    }
}
