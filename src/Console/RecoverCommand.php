<?php

namespace Noop\Commerce\Console;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Noop\Commerce\Billing;
use Noop\Commerce\Commerce;
use Noop\Commerce\Contracts\Payable;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentSource;
use Noop\Commerce\Exceptions\DocumentNotIssuable;
use Noop\Commerce\Models\PaymentAllocation;
use Throwable;

/**
 * Requests the documents a process that died between a commit and its after-commit sync left
 * missing: every order touched (unless the host owns the orders table) and every payable allocated
 * a payment in the last 24 hours is synced again, once per run. A failed document is never
 * requested again here.
 */
class RecoverCommand extends Command
{
    protected $signature = 'commerce:recover';

    protected $description = 'Request the Moloni documents missing for recent orders and payments';

    public function handle(Billing $billing): int
    {
        $since = now()->subDay();
        $seen = [];
        $failed = 0;
        $waiting = 0;

        $sync = function (string $type, int|string $id, Closure $resolve) use ($billing, &$seen, &$failed, &$waiting) {
            if (isset($seen["{$type}:{$id}"])) {
                return;
            }

            $seen["{$type}:{$id}"] = true;

            try {
                $payable = $resolve();

                if ($payable instanceof Model && $payable instanceof Payable) {
                    $billing->sync($payable);
                }
            } catch (DocumentNotIssuable $e) {
                // Asking again changes nothing until someone acts: each problem is reported once, not
                // every run. A hidden cause is told by its code and where it was thrown: its message may vary,
                // except for a missing model, all thrown by the same line, whose message names it.
                $cause = $e->getPrevious();
                $problem = md5($e->getMessage().($cause === null ? '' : $cause::class.$cause->getCode().$cause->getFile().$cause->getLine().($cause instanceof ModelNotFoundException ? $cause->getMessage() : '')));

                // Without a cache, every run: throwing here would stop the others.
                if (rescue(fn () => Cache::add("commerce-not-issuable:{$type}:{$id}:{$problem}", true, now()->addDays(2)), true, report: false)) {
                    report($e);
                }

                $waiting++;
            } catch (Throwable $e) {
                // One payable must not stop the others. Only the first is reported: a request
                // refused before any document exists would otherwise be reported every run.
                if ($failed === 0) {
                    report($e);
                }

                $failed++;
            }
        };

        // At level 3 the host owns the orders table; the allocations pass below covers its payables.
        if (! Commerce::$ignoreOrderMigrations) {
            Commerce::orderModel()::query()
                ->whereIn('status', [OrderStatus::PendingPayment, OrderStatus::PartiallyPaid, OrderStatus::Paid])
                ->where('updated_at', '>=', $since)
                ->lazyById()
                ->each(fn (Model $order) => $sync($order->getMorphClass(), $order->getKey(), fn () => $order));
        }

        // A payment under review allocated now touches neither the payment nor the payable. An
        // imported payment never gets a document requested.
        PaymentAllocation::query()
            ->where('created_at', '>=', $since)
            ->whereHas('payment', fn ($payment) => $payment->whereNull('voided_at')->where('source', '!=', PaymentSource::Import))
            ->lazyById()
            ->each(fn (PaymentAllocation $allocation) => $sync($allocation->payable_type, $allocation->payable_id, fn () => $allocation->payable));

        if ($failed > 0) {
            $this->components->warn("{$failed} payables failed to sync; the first was reported.");
        }

        if ($waiting > 0) {
            $this->components->warn("{$waiting} payables have a document that cannot be issued until someone acts; each is reported once.");
        }

        return self::SUCCESS;
    }
}
