<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;

/**
 * Two cashiers post a receivable payment against the same remaining balance.
 * ReceivableService still has a no-op lockForUpdate on SQLite; the immediate
 * transaction must serialise both read-check-insert units so the second one
 * sees the reduced remaining balance and is rejected.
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
}
