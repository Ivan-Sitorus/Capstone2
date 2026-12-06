<?php

namespace Tests\Feature\Concurrency;

use App\Services\InventoryService;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;
use Throwable;

/**
 * A second connection holds the SQLite write lock. The production service must
 * surface a bounded SQLITE_BUSY (after the helper's backoffs), leave no partial
 * deduction, and succeed once the lock is released.
 */
class StockBusyRetryTest extends TestCase
{
    use InteractsWithRaceDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootRaceDatabase();

        $workerConfig = $this->raceConnectionConfig();
        $workerConfig['busy_timeout'] = 0;

        config(['database.connections.'.$this->busyConnection => $workerConfig]);

        DB::purge($this->busyConnection);
        config(['database.default' => $this->busyConnection]);
    }

    protected function tearDown(): void
    {
        $this->shutdownRaceDatabase();

        parent::tearDown();
    }

    public function test_busy_stock_write_is_bounded_then_succeeds_after_lock_release(): void
    {
        $fixture = $this->seedStockMenu(1.0, 'Busy');
        $items = [[
            'menu_id' => $fixture['menu_id'],
            'quantity' => 1,
            'reference' => 'busy-retry',
            'usage_date' => now()->toDateString(),
        ]];

        $holder = DB::connection($this->raceConnection);
        $worker = DB::connection($this->busyConnection);

        $holder->beginTransaction();
        $holder->table('ingredient_batches')->where('id', $fixture['batch_id'])->update(['quantity' => 1.0]);

        $startedAt = hrtime(true);
        $caught = null;

        try {
            app(InventoryService::class)->decreaseStockForOrder($items);
        } catch (Throwable $e) {
            $caught = $e;
        }

        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        $this->assertNotNull(
            $caught,
            'The attempt must not succeed while another connection holds the write lock.'
        );
        $this->assertTrue(
            SqliteRetry::isBusy($caught),
            'Expected SQLITE_BUSY, got '.$caught::class.': '.$caught->getMessage()
        );
        $this->assertSame(0, $worker->transactionLevel());
        $this->assertGreaterThanOrEqual(
            25,
            $elapsedMs,
            'The helper should pause for the two backoffs before giving up.'
        );
        $this->assertLessThan(2_000, $elapsedMs);

        // No partial write from the failed attempts.
        $this->assertSame(
            1.0,
            (float) $holder->table('ingredient_batches')->where('id', $fixture['batch_id'])->value('quantity')
        );
        $this->assertSame(0, (int) $holder->table('stock_movements')->count());

        $holder->rollBack();

        $result = app(InventoryService::class)->decreaseStockForOrder($items);

        $this->assertTrue($result['success']);
        $this->assertSame(
            0.0,
            (float) $worker->table('ingredient_batches')->where('id', $fixture['batch_id'])->value('quantity')
        );
        $this->assertSame(1, (int) $worker->table('stock_movements')->where('movement_type', 'sale')->count());
    }
}
