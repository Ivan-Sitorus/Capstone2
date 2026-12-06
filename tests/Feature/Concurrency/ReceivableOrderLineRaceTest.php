<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;

/**
 * Two cashiers build receivable order lines for the last available serving at
 * the same time. OrderLineBuilder no longer relies on a no-op menu row lock;
 * the caller's immediate transaction plus the guarded batch deduction must let
 * only one order commit and must never leave a negative batch or an orphan row.
 */
class ReceivableOrderLineRaceTest extends TestCase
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

    public function test_two_receivable_creations_for_the_last_serving_have_one_winner(): void
    {
        $fixture = $this->seedStockMenu(1.0, 'Receivable');
        $firstCashier = $this->insertRaceUser();
        $secondCashier = $this->insertRaceUser();

        $results = $this->runRaceWorkers('receivable', [
            ['menu_id' => $fixture['menu_id'], 'quantity' => 1, 'user_id' => $firstCashier],
            ['menu_id' => $fixture['menu_id'], 'quantity' => 1, 'user_id' => $secondCashier],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'rejected']);

        $db = DB::connection($this->raceConnection);

        $this->assertSame(1, (int) $db->table('orders')->count());
        $this->assertSame(1, (int) $db->table('order_items')->count());
        $this->assertSame(
            0.0,
            (float) $db->table('ingredient_batches')->where('id', $fixture['batch_id'])->value('quantity'),
            'The last serving should be fully deducted, never negative.'
        );
        $this->assertSame(1, (int) $db->table('stock_movements')->where('movement_type', 'sale')->count());
        $this->assertSame(0, (int) $db->table('stock_movements')->where('quantity_after', '<', 0)->count());

        $order = $db->table('orders')->first(['total_amount', 'payment_method', 'status']);

        $this->assertSame(10_000, (int) $order->total_amount);
        $this->assertSame('pay_later', (string) $order->payment_method);
        $this->assertSame('unpaid', (string) $order->status);
    }
}
