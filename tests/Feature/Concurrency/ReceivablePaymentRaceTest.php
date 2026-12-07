<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;

/**
 * Two cashiers post a receivable payment against the same remaining balance.
 * SQLite has no row locks; the immediate transaction plus the conditional
 * balance guard and in-transaction re-read serialise both units, so the second
 * one sees the reduced remaining balance and is rejected.
 */
class ReceivablePaymentRaceTest extends TestCase
{
    use InteractsWithRaceDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootRaceDatabase();
    }

    protected function tearDown(): void
    {
        $this->shutdownRaceDatabase();

        parent::tearDown();
    }

    public function test_two_receivable_payments_do_not_exceed_the_remaining_balance(): void
    {
        $orderId = $this->insertRaceOrder([
            'status' => 'unpaid',
            'order_type' => 'cashier',
            'payment_method' => 'pay_later',
            'total_amount' => 10_000,
        ]);

        $firstCashier = $this->insertRaceUser();
        $secondCashier = $this->insertRaceUser();

        // Each payment fits on its own, but both together exceed the 10.000
        // balance. Only one may commit.
        $results = $this->runRaceWorkers('payment', [
            ['order_id' => $orderId, 'user_id' => $firstCashier, 'amount' => 6_000],
            ['order_id' => $orderId, 'user_id' => $secondCashier, 'amount' => 6_000],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'rejected']);

        $db = DB::connection($this->raceConnection);
        $payments = $db->table('order_payments')->where('order_id', $orderId)->whereNull('voided_at');

        $this->assertSame(1, (int) (clone $payments)->count());
        $this->assertSame(6_000, (int) (clone $payments)->sum('amount'));

        $order = $db->table('orders')->where('id', $orderId)->first(['total_amount', 'status']);
        $this->assertSame(10_000, (int) $order->total_amount);
        $this->assertSame('unpaid', (string) $order->status);
    }

    public function test_two_concurrent_payments_can_fill_the_exact_remaining_balance(): void
    {
        $orderId = $this->insertRaceOrder([
            'status' => 'unpaid',
            'order_type' => 'cashier',
            'payment_method' => 'pay_later',
            'total_amount' => 10_000,
        ]);

        $firstCashier = $this->insertRaceUser();
        $secondCashier = $this->insertRaceUser();

        // Each payment is the exact last balance. The immediate transaction
        // serialises the aggregate guard, so both must commit and exactly fill
        // the order without exceeding it.
        $results = $this->runRaceWorkers('payment', [
            ['order_id' => $orderId, 'user_id' => $firstCashier, 'amount' => 5_000],
            ['order_id' => $orderId, 'user_id' => $secondCashier, 'amount' => 5_000],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'ok']);

        $db = DB::connection($this->raceConnection);
        $payments = $db->table('order_payments')->where('order_id', $orderId)->whereNull('voided_at');

        $this->assertSame(2, (int) (clone $payments)->count());
        $this->assertSame(10_000, (int) (clone $payments)->sum('amount'));

        $order = $db->table('orders')->where('id', $orderId)->first(['total_amount', 'status']);
        $this->assertSame(10_000, (int) $order->total_amount);
        $this->assertSame('completed', (string) $order->status);
    }

    public function test_two_admins_voiding_the_same_payment_keep_one_audit_note(): void
    {
        $orderId = $this->insertRaceOrder([
            'status' => 'completed',
            'order_type' => 'cashier',
            'payment_method' => 'pay_later',
            'total_amount' => 10_000,
        ]);

        $cashier = $this->insertRaceUser();
        $firstAdmin = $this->insertRaceUser('admin');
        $secondAdmin = $this->insertRaceUser('admin');

        $db = DB::connection($this->raceConnection);

        $paymentId = (int) $db->table('order_payments')->insertGetId([
            'order_id' => $orderId,
            'amount' => 10_000,
            'payment_date' => now(),
            'payment_method' => 'cash',
            'cashier_id' => $cashier,
            'note' => 'Setoran awal',
            'voided_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Both admins target the same active row. The conditional
        // `voided_at IS NULL` update lets exactly one append the audit note;
        // the other re-reads the already voided row and succeeds idempotently.
        $results = $this->runRaceWorkers('void', [
            ['payment_id' => $paymentId, 'user_id' => $firstAdmin, 'reason' => 'Salah input'],
            ['payment_id' => $paymentId, 'user_id' => $secondAdmin, 'reason' => 'Duplikat'],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'ok']);

        $payment = $db->table('order_payments')->where('id', $paymentId)->first();

        $this->assertNotNull($payment->voided_at);
        $this->assertStringContainsString('Setoran awal', (string) $payment->note);
        $this->assertSame(1, substr_count((string) $payment->note, 'Void:'));

        $order = $db->table('orders')->where('id', $orderId)->first(['total_amount', 'status']);
        $this->assertSame(10_000, (int) $order->total_amount);
        $this->assertSame('unpaid', (string) $order->status);
    }
}
