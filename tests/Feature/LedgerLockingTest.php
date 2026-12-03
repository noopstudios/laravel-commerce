<?php

/*
 * Row locks on real MySQL/InnoDB and PostgreSQL, which SQLite compiles away. See tests/Concurrency.php
 * for the variables; the tests are skipped without them.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Models\PaymentAllocation;
use Noop\Commerce\Tests\Concurrency;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Facades\Moloni;

afterEach(fn () => Concurrency::tearDown());

it('waits for the order row lock before recording a payment', function (string $driver) {
    Concurrency::setUp($driver);
    $order = Order::factory()->create(['billing_flow' => BillingFlow::InvoiceFirst]);
    $order->addItem(['name' => 'Consulting', 'unit_net_price' => '10', 'tax_rate' => 23]);
    $order->confirm();

    // Another transaction holds the order row.
    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    $t2->table('orders')->where('id', $order->id)->lockForUpdate()->first();
    DB::connection('t1')->statement($driver === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn () => Commerce::recordPayment([[$order, 1230]], PaymentMethod::Transfer, now()))
            ->toThrow(QueryException::class, $driver === 'pgsql' ? 'lock timeout' : 'Lock wait timeout');
    } finally {
        $t2->rollBack();
    }

    expect(Payment::query()->count())->toBe(0)
        ->and($order->refresh()->status)->toBe(OrderStatus::PendingPayment);

    // Once the lock is released, the same payment goes through.
    Commerce::recordPayment([[$order, 1230]], PaymentMethod::Transfer, now());

    expect($order->status)->toBe(OrderStatus::Paid);
})->with(Concurrency::DRIVERS);

it('imports a payment once when two clients import the same external id at the same time', function (string $driver) {
    Concurrency::requireFork();
    Concurrency::setUp($driver);
    $order = Order::factory()->create(['billing_flow' => BillingFlow::PayFirst]);
    $order->addItem(['name' => 'Consulting', 'unit_net_price' => '10', 'tax_rate' => 23]);
    $order->confirm();
    Moloni::adoptKnown(new KnownDocument(DocumentType::InvoiceReceipt, 501, 1, 'LEGACY-1', 'FR/1', 1230, null, now()), $order);

    // Each client inside a host transaction that goes on after the import: on PostgreSQL the
    // loser's failed insert must not abort it.
    $import = fn (): string => DB::transaction(function () use ($order) {
        $payment = Commerce::importPayment([[$order, 1230]], PaymentMethod::Transfer, now(), 'crm-1');
        DB::table('payments')->count();

        return (string) $payment->id;
    });
    $afterPreCheck = fn (Closure $then) => DB::listen(function (QueryExecuted $query) use ($then) {
        if (str_contains($query->sql, 'idempotency_key') && ! str_contains($query->sql, 'for update')) {
            $then();
        }
    });

    // Another transaction holds the order row, so neither client commits before both found no
    // payment under the key: the loser meets the winner's on the unique key.
    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    $t2->table('orders')->where('id', $order->id)->lockForUpdate()->first();

    try {
        [$other, $ready] = Concurrency::fork(function (Closure $ready) use ($import, $afterPreCheck): string {
            $afterPreCheck($ready);

            return $import();
        });

        expect($ready())->toBeTrue();

        $afterPreCheck(function () use ($t2) {
            if ($t2->transactionLevel() > 0) {
                $t2->rollBack();
            }
        });
        $id = $import();
    } finally {
        if ($t2->transactionLevel() > 0) {
            $t2->rollBack();
        }
    }

    expect($other())->toBe($id)
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);
})->with(Concurrency::DRIVERS);
