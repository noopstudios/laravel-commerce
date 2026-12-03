<?php

/*
 * Row locks on real MySQL/InnoDB and PostgreSQL, which SQLite compiles away. See tests/Concurrency.php
 * for the variables; the tests are skipped without them.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;
use Noop\Commerce\Models\Payment;
use Noop\Commerce\Tests\Concurrency;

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
