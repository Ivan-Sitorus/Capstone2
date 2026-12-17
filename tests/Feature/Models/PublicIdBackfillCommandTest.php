<?php

namespace Tests\Feature\Models;

use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicIdBackfillCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_and_verify_commands_are_registered(): void
    {
        $commands = Artisan::all();

        $this->assertArrayHasKey('public_ids:backfill', $commands);
        $this->assertArrayHasKey('public_ids:verify', $commands);
        $this->assertTrue($commands['public_ids:backfill']->getDefinition()->hasOption('dry-run'));
    }

    public function test_dry_run_reports_without_writing_any_public_id(): void
    {
        $this->seedNullPublicIdRows();

        $this->artisan('public_ids:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: 14 public_id(s) would be filled across 14 tables; no rows were written.')
            ->assertExitCode(0);

        foreach (PublicId::TABLES as $table) {
            $this->assertSame(
                1,
                DB::table($table)->whereNull('public_id')->count(),
                "Dry run wrote a public_id to {$table}",
            );
        }
    }

    public function test_backfill_fills_all_fourteen_tables_and_is_idempotent(): void
    {
        $this->seedNullPublicIdRows();

        $this->artisan('public_ids:backfill')
            ->expectsOutputToContain('Backfill complete: 14 public_id(s) filled; 0 NULL remaining.')
            ->assertExitCode(0);

        $all = [];

        foreach (PublicId::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('public_id')->count(), "{$table} still has NULL");

            foreach (DB::table($table)->pluck('public_id') as $value) {
                $this->assertTrue(PublicId::isValid($value), "{$table}.public_id is not a UUID: {$value}");
                $all[] = $value;
            }
        }

        $this->assertCount(14, $all);
        $this->assertCount(14, array_unique($all));

        $this->artisan('public_ids:backfill')
            ->expectsOutputToContain('Backfill complete: 0 public_id(s) filled; 0 NULL remaining.')
            ->assertExitCode(0);

        foreach (PublicId::TABLES as $table) {
            $this->assertSame(1, DB::table($table)->count(), "Backfill duplicated rows in {$table}");
        }
    }

    public function test_verify_exits_zero_only_when_no_null_public_id_remains(): void
    {
        $this->seedNullPublicIdRows();

        $this->artisan('public_ids:verify')
            ->expectsOutputToContain('public_ids:verify gagal: 14 baris masih memiliki public_id NULL.')
            ->assertExitCode(1);

        $this->artisan('public_ids:backfill')->assertExitCode(0);

        $this->artisan('public_ids:verify')
            ->expectsOutputToContain('public_ids:verify OK: 0 NULL public_id across 14 tables.')
            ->assertExitCode(0);

        DB::table('menu_categories')->insert(['name' => 'Raw insert without public_id']);

        $this->artisan('public_ids:verify')
            ->expectsOutputToContain('public_ids:verify gagal: 1 baris masih memiliki public_id NULL.')
            ->assertExitCode(1);

        $this->artisan('public_ids:backfill')->assertExitCode(0);

        $this->artisan('public_ids:verify')->assertExitCode(0);
    }

    public function test_verify_rejects_invalid_uuid_values(): void
    {
        $this->seedNullPublicIdRows();
        $this->artisan('public_ids:backfill')->assertExitCode(0);

        DB::table('menu_categories')->update(['public_id' => '01JORDER000000000000000001']);

        $this->artisan('public_ids:verify')
            ->expectsOutputToContain('bukan UUID valid')
            ->assertExitCode(1);
    }

    public function test_commands_are_safe_on_empty_tables(): void
    {
        $this->artisan('public_ids:backfill', ['--dry-run' => true])->assertExitCode(0);
        $this->artisan('public_ids:backfill')
            ->expectsOutputToContain('Backfill complete: 0 public_id(s) filled; 0 NULL remaining.')
            ->assertExitCode(0);
        $this->artisan('public_ids:verify')->assertExitCode(0);
    }

    /**
     * Insert one row per public_id table using raw DB inserts so the
     * Eloquent creating hook cannot fill `public_id`. This is the exact
     * shape of the legacy data that Release B must backfill.
     */
    private function seedNullPublicIdRows(): void
    {
        $now = now();

        $userId = DB::table('users')->insertGetId([
            'name' => 'Backfill User',
            'email' => 'backfill@example.test',
            'role' => 'admin',
            'status' => 'active',
            'password' => 'not-a-real-password',
            'must_change_password' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $categoryId = DB::table('menu_categories')->insertGetId(['name' => 'Backfill Category']);

        $menuId = DB::table('menus')->insertGetId([
            'category_id' => $categoryId,
            'name' => 'Backfill Menu',
            'price' => 10000,
            'cost_price' => 6000,
            'status' => 'active',
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Backfill Ingredient',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        $batchId = DB::table('ingredient_batches')->insertGetId([
            'ingredient_id' => $ingredientId,
            'quantity' => 100,
            'batch_code' => 'BAT-010126-001',
            'total_cost' => 50000,
            'payment_status' => 'unpaid',
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'order_code' => 'ORD-010126-0001',
            'status' => 'pending',
            'order_type' => 'cashier',
            'payment_method' => 'cash',
            'total_amount' => 10000,
        ]);

        $orderItemId = DB::table('order_items')->insertGetId([
            'order_id' => $orderId,
            'menu_id' => $menuId,
            'quantity' => 1,
            'unit_price' => 10000,
            'subtotal' => 10000,
        ]);

        DB::table('order_payments')->insert([
            'order_id' => $orderId,
            'amount' => 10000,
            'payment_date' => $now,
            'payment_method' => 'cash',
            'cashier_id' => $userId,
        ]);

        DB::table('batch_payments')->insert([
            'ingredient_batch_id' => $batchId,
            'amount' => 50000,
            'payment_date' => $now,
            'payment_method' => 'cash',
        ]);

        $adjustmentId = DB::table('stock_adjustments')->insertGetId([
            'ingredient_id' => $ingredientId,
            'adjustment_type' => 'increase',
            'quantity' => 10,
            'quantity_before' => 90,
            'quantity_after' => 100,
            'reported_by' => $userId,
        ]);

        DB::table('stock_movements')->insert([
            'ingredient_id' => $ingredientId,
            'ingredient_batch_id' => $batchId,
            'order_id' => $orderId,
            'order_item_id' => $orderItemId,
            'stock_adjustment_id' => $adjustmentId,
            'movement_type' => 'sale',
            'quantity_before' => 100,
            'quantity_change' => -1,
            'quantity_after' => 99,
        ]);

        DB::table('cashier_histories')->insert([
            'user_id' => $userId,
            'session_id' => 'backfill-session',
            'started_at' => $now,
            'is_active' => true,
        ]);

        DB::table('datamining_runs')->insert([
            'type' => 'sales_forecast',
            'status' => 'completed',
        ]);

        DB::table('report_exports')->insert([
            'user_id' => $userId,
            'report_type' => 'sales',
            'date_from' => $now->toDateString(),
            'date_to' => $now->toDateString(),
            'status' => 'pending',
        ]);
    }
}
