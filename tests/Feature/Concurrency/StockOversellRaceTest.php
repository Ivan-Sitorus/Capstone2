<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;

/**
 * Two real processes compete for the last stock unit. SQLite has no row locks,
 * so correctness must come from the immediate transaction plus the conditional
 * batch update: exactly one attempt may succeed and stock must never go below
 * zero.
 */
class StockOversellRaceTest extends TestCase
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

    public function test_last_stock_unit_has_one_winner_for_cashier_deduction(): void
    {
        $fixture = $this->seedStockMenu(1.0, 'Deduct');

        $results = $this->runRaceWorkers('deduct', [
            ['menu_id' => $fixture['menu_id'], 'quantity' => 1],
            ['menu_id' => $fixture['menu_id'], 'quantity' => 1],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'rejected']);

        $db = DB::connection($this->raceConnection);

        $this->assertSame(
            0.0,
            (float) $db->table('ingredient_batches')->where('id', $fixture['batch_id'])->value('quantity'),
            'The last unit should be fully deducted, never negative.'
        );
        $this->assertSame(1, (int) $db->table('stock_movements')->where('movement_type', 'sale')->count());
        $this->assertSame(0, (int) $db->table('stock_movements')->where('quantity_after', '<', 0)->count());
    }

    public function test_last_stock_unit_has_one_winner_for_qr_reservation(): void
    {
        $fixture = $this->seedStockMenu(1.0, 'Reserve');
        $firstOrder = $this->insertRaceOrder();
        $secondOrder = $this->insertRaceOrder();

        $results = $this->runRaceWorkers('reserve', [
            ['order_id' => $firstOrder, 'menu_id' => $fixture['menu_id'], 'quantity' => 1],
            ['order_id' => $secondOrder, 'menu_id' => $fixture['menu_id'], 'quantity' => 1],
        ]);

        $this->assertWorkerStatuses($results, ['ok', 'rejected']);

        $db = DB::connection($this->raceConnection);

        $this->assertSame(1, (int) $db->table('stock_reservations')->count());
        $this->assertSame(
            1,
            (int) $db->table('stock_reservations')->where('status', 'active')->sum('quantity')
        );
        $this->assertSame(
            1.0,
            (float) $db->table('ingredient_batches')->where('id', $fixture['batch_id'])->value('quantity'),
            'A QR hold must not touch the physical batch.'
        );
    }
}
