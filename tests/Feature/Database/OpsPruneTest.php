<?php

namespace Tests\Feature\Database;

use App\Console\Commands\OpsPrune;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * P1-15: `ops:prune` hanya memangkas tabel operasional.
 *
 * Setiap test memakai file SQLite sementara yang dimigrasi penuh, sehingga
 * skema nyata (termasuk foreign key orders/payments/stock) ikut diuji tanpa
 * menyentuh database pengembangan atau database test bersama.
 */
class OpsPruneTest extends TestCase
{
    private const CONNECTION = 'ops_prune_temp';

    /**
     * Tabel bisnis/finansial yang tidak boleh disentuh oleh `ops:prune`.
     * Satu baris diisi di setiap tabel dan jumlahnya dibandingkan sebelum
     * dan sesudah pruning.
     *
     * @var list<string>
     */
    private const BUSINESS_TABLES = [
        'users',
        'menu_categories',
        'cafe_tables',
        'menus',
        'ingredients',
        'ingredient_batches',
        'menu_ingredients',
        'orders',
        'order_items',
        'order_payments',
        'batch_payments',
        'stock_adjustments',
        'stock_movements',
        'stock_reservations',
        'datamining_runs',
        'report_exports',
        'app_settings',
    ];

    /**
     * Tabel operasional yang tidak ada di allowlist P1-15 (plan §3.3 tidak
     * memasukkan `job_batches`), sehingga juga harus tetap utuh.
     *
     * @var list<string>
     */
    private const UNPRUNED_OPERATIONAL_TABLES = [
        'job_batches',
    ];

    private string $databasePath;

    private ?string $previousDefaultConnection = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Receipt test merender Blade/Inertia; jangan bergantung pada artefak
        // build frontend lane lain yang bisa berubah kapan saja.
        $this->withoutVite();

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));

        $path = tempnam(sys_get_temp_dir(), 'minepos-p115-');

        if ($path === false) {
            $this->fail('Tidak dapat membuat file SQLite sementara untuk test P1-15.');
        }

        $this->databasePath = $path;

        config()->set('database.connections.'.self::CONNECTION, [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ]);

        DB::purge(self::CONNECTION);

        $this->previousDefaultConnection = config('database.default');

        config()->set('database.default', self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);

        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);

        if ($this->previousDefaultConnection !== null) {
            DB::setDefaultConnection($this->previousDefaultConnection);
        }

        Carbon::setTestNow();

        foreach ([$this->databasePath, $this->databasePath.'-wal', $this->databasePath.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_dry_run_reports_counts_per_table_without_deleting(): void
    {
        $this->seedOperationalRows();

        $command = $this->artisan('ops:prune', ['--dry-run' => true]);

        $this->expectCounts($command, 1);
        $command
            ->expectsOutputToContain('Akan dihapus: 11 baris.')
            ->expectsOutputToContain('Tidak ada tabel bisnis yang disentuh.')
            ->assertExitCode(0)
            ->run();

        // Satu baris lama + satu baris baru di setiap tabel tetap ada.
        $this->assertOperationalTableCounts(2);
    }

    public function test_dry_run_reports_the_same_counts_that_the_real_run_deletes(): void
    {
        $this->seedOperationalRows(oldCount: 2, freshCount: 1);

        $dryRun = $this->artisan('ops:prune', ['--dry-run' => true]);

        $this->expectCounts($dryRun, 2);
        $dryRun
            ->expectsOutputToContain('Akan dihapus: 22 baris.')
            ->assertExitCode(0)
            ->run();

        $this->assertOperationalTableCounts(3);

        $realRun = $this->artisan('ops:prune');

        $this->expectCounts($realRun, 2);
        $realRun
            ->expectsOutputToContain('Dihapus: 22 baris.')
            ->assertExitCode(0)
            ->run();

        $this->assertOperationalTableCounts(1);
    }

    public function test_command_is_registered(): void
    {
        $this->artisan('list', ['--raw' => true])
            ->expectsOutputToContain('ops:prune')
            ->assertExitCode(0);
    }

    public function test_prunes_expired_operational_rows_and_keeps_business_tables_intact(): void
    {
        $business = $this->seedBusinessRows();

        $this->seedOperationalRows();

        $businessCounts = $this->businessRowCounts();

        $command = $this->artisan('ops:prune');
        $this->expectCounts($command, 1);
        $command
            ->expectsOutputToContain('Dihapus: 11 baris.')
            ->expectsOutputToContain('Selesai; hanya tabel operasional yang diproses.')
            ->assertExitCode(0)
            ->run();

        // Baris kedaluwarsa hilang; baris yang masih dalam retensi tetap ada.
        $this->assertOperationalTableCounts(1);

        // Tidak ada cascade ke data bisnis/finansial.
        $this->assertSame($businessCounts, $this->businessRowCounts());
        $this->assertDatabaseHas('orders', [
            'id' => $business['order_id'],
            'receipt_token' => $business['receipt_token'],
            'total_amount' => 40000,
        ]);
        $this->assertDatabaseHas('order_items', ['id' => $business['order_item_id']]);
        $this->assertDatabaseHas('order_payments', ['id' => $business['order_payment_id']]);
        $this->assertDatabaseHas('stock_movements', ['id' => $business['stock_movement_id']]);
        $this->assertDatabaseHas('datamining_runs', ['id' => $business['datamining_run_id']]);
        $this->assertDatabaseHas('report_exports', ['id' => $business['report_export_id']]);

        // `audit_events` dan `cashier_histories` punya retensi eksplisit;
        // hanya baris lama yang dipangkas, baris baru harus tetap ada.
        $this->assertDatabaseHas('audit_events', ['event' => 'ops.prune.fresh']);
        $this->assertDatabaseHas('cashier_histories', ['session_id' => 'cashier-session-fresh-0']);

        // `job_batches` tidak ada di allowlist P1-15 dan tidak boleh ikut
        // dipangkas bersama `jobs`.
        $this->assertDatabaseHas('job_batches', ['id' => 'p115-batch']);
    }

    public function test_batch_processing_deletes_every_candidate(): void
    {
        $this->seedOperationalRows(oldCount: 9, freshCount: 2);

        $command = $this->artisan('ops:prune', ['--batch' => 4]);

        $this->expectCounts($command, 9);
        $command
            ->expectsOutputToContain('Dihapus: 99 baris.')
            ->assertExitCode(0)
            ->run();

        $this->assertOperationalTableCounts(2);
    }

    public function test_command_is_idempotent(): void
    {
        $this->seedOperationalRows(oldCount: 3, freshCount: 1);

        $this->artisan('ops:prune')
            ->expectsOutputToContain('Dihapus: 33 baris.')
            ->assertExitCode(0);

        $this->artisan('ops:prune')
            ->expectsOutputToContain('sessions: 0')
            ->expectsOutputToContain('Dihapus: 0 baris.')
            ->assertExitCode(0);

        $this->assertOperationalTableCounts(1);
    }

    public function test_receipt_token_and_order_remain_valid_after_prune(): void
    {
        $business = $this->seedBusinessRows();
        $this->seedOperationalRows(oldCount: 2, freshCount: 1);

        $this->artisan('ops:prune')->assertExitCode(0);

        $order = DB::table('orders')
            ->where('receipt_token', $business['receipt_token'])
            ->first();

        $this->assertNotNull($order, 'Baris order tidak boleh ikut terhapus.');
        $this->assertSame($business['order_id'], (int) $order->id);

        $this->get('/struk-pesanan/'.$business['receipt_token'])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.receipt_token', $business['receipt_token'])
                ->where('order.order_code', $business['order_code'])
                ->where('order.total_amount', 40000));
    }

    public function test_days_options_move_the_retention_cutoff(): void
    {
        $now = Carbon::now();

        DB::table('sessions')->insert([
            'id' => 'ten-day-session',
            'user_id' => null,
            'ip_address' => null,
            'user_agent' => null,
            'payload' => '',
            'last_activity' => $now->copy()->subDays(10)->getTimestamp(),
        ]);

        DB::table('audit_events')->insert([
            'occurred_at' => $now->copy()->subDays(10),
            'event' => 'ops.prune.test',
        ]);

        // Default 30/365 hari: baris 10 hari belum memenuhi cutoff.
        $this->artisan('ops:prune', ['--dry-run' => true])
            ->expectsOutputToContain('sessions: 0')
            ->expectsOutputToContain('audit_events: 0')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertSame(1, DB::table('audit_events')->count());

        // Override retensi membuat baris 10 hari menjadi kandidat.
        $this->artisan('ops:prune', [
            '--days' => 7,
            '--audit-days' => 7,
        ])
            ->expectsOutputToContain('sessions: 1')
            ->expectsOutputToContain('audit_events: 1')
            ->expectsOutputToContain('Dihapus: 2 baris.')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('audit_events')->count());
    }

    private function expectCounts(mixed $command, int $expected): void
    {
        foreach (OpsPrune::OPERATIONAL_TABLES as $table) {
            // Exact match, bukan substring: "jobs: 1" adalah substring dari
            // "failed_jobs: 1" sehingga matcher substring bisa tertukar.
            $command->expectsOutput("{$table}: {$expected}");
        }
    }

    private function assertOperationalTableCounts(int $expected): void
    {
        foreach (OpsPrune::OPERATIONAL_TABLES as $table) {
            $this->assertSame(
                $expected,
                DB::table($table)->count(),
                "Jumlah baris tabel operasional [{$table}] tidak sesuai.",
            );
        }
    }

    /**
     * @return array<string, int>
     */
    private function businessRowCounts(): array
    {
        $counts = [];

        foreach (self::BUSINESS_TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        foreach (self::UNPRUNED_OPERATIONAL_TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * Isi satu baris lama (kedaluwarsa) dan satu baris baru (masih valid) di
     * setiap tabel operasional.
     */
    private function seedOperationalRows(int $oldCount = 1, int $freshCount = 1): void
    {
        $now = Carbon::now();
        $userId = $this->createUser('ops-prune-owner@example.test');

        $operationalOld = $now->copy()->subDays(31);
        $operationalFresh = $now->copy()->subHours(2);
        $auditOld = $now->copy()->subDays(366);
        $auditFresh = $now->copy()->subDays(10);
        $cashierOld = $now->copy()->subMonths(25);
        $cashierFresh = $now->copy()->subHours(2);
        $recoveryOld = $now->copy()->subDays(181);
        $recoveryFresh = $now->copy()->subDays(10);
        $resetOld = $now->copy()->subMinutes(61);
        $resetFresh = $now->copy()->subMinutes(30);
        $expiredAt = $now->copy()->subMinute();
        $validUntil = $now->copy()->addHour();

        for ($i = 0; $i < $oldCount; $i++) {
            $this->insertOperationalRowSet(
                index: $i,
                userId: $userId,
                operationalAt: $operationalOld,
                auditAt: $auditOld,
                cashierAt: $cashierOld,
                recoveryAt: $recoveryOld,
                resetAt: $resetOld,
                expiresAt: $expiredAt,
                suffix: 'old',
            );
        }

        for ($i = 0; $i < $freshCount; $i++) {
            $this->insertOperationalRowSet(
                index: $i,
                userId: $userId,
                operationalAt: $operationalFresh,
                auditAt: $auditFresh,
                cashierAt: $cashierFresh,
                recoveryAt: $recoveryFresh,
                resetAt: $resetFresh,
                expiresAt: $validUntil,
                suffix: 'fresh',
            );
        }
    }

    private function insertOperationalRowSet(
        int $index,
        int $userId,
        Carbon $operationalAt,
        Carbon $auditAt,
        Carbon $cashierAt,
        Carbon $recoveryAt,
        Carbon $resetAt,
        Carbon $expiresAt,
        string $suffix,
    ): void {
        $now = Carbon::now();
        $id = "{$suffix}-{$index}";

        DB::table('sessions')->insert([
            'id' => "session-{$id}",
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'P1-15 test',
            'payload' => '',
            'last_activity' => $operationalAt->getTimestamp(),
        ]);

        DB::table('cache')->insert([
            'key' => "cache-{$id}",
            'value' => 'value',
            'expiration' => $expiresAt->getTimestamp(),
        ]);

        DB::table('cache_locks')->insert([
            'key' => "cache-lock-{$id}",
            'owner' => 'p115',
            'expiration' => $expiresAt->getTimestamp(),
        ]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $operationalAt->getTimestamp(),
            'created_at' => $operationalAt->getTimestamp(),
        ]);

        DB::table('failed_jobs')->insert([
            'uuid' => "failed-{$id}",
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'P1-15 test exception',
            'failed_at' => $operationalAt,
        ]);

        DB::table('audit_events')->insert([
            'occurred_at' => $auditAt,
            'event' => "ops.prune.{$suffix}",
            'actor_id' => $userId,
            'context' => '{}',
        ]);

        DB::table('rate_limits')->insert([
            'key' => "rate-{$id}",
            'scope' => 'default',
            'attempts' => 1,
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('idempotency_keys')->insert([
            'key' => "idempotency-{$id}",
            'scope' => 'default',
            'request_hash' => str_repeat('a', 64),
            'response_code' => 200,
            'response_body' => '{}',
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('password_recovery_codes')->insert([
            'user_id' => $userId,
            'code_hash' => "hash-{$id}",
            'used_at' => null,
            'created_at' => $recoveryAt,
            'updated_at' => $recoveryAt,
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => "reset-{$id}@example.test",
            'token' => "token-{$id}",
            'created_at' => $resetAt,
        ]);

        DB::table('cashier_histories')->insert([
            'user_id' => $userId,
            'session_id' => "cashier-session-{$id}",
            'started_at' => $cashierAt,
            'ended_at' => $cashierAt,
            'last_activity_at' => $cashierAt,
            'is_active' => false,
            'created_at' => $cashierAt,
            'updated_at' => $cashierAt,
        ]);
    }

    /**
     * @return array{
     *     order_id: int,
     *     order_code: string,
     *     receipt_token: string,
     *     order_item_id: int,
     *     order_payment_id: int,
     *     stock_movement_id: int,
     *     datamining_run_id: int,
     *     report_export_id: int
     * }
     */
    private function seedBusinessRows(): array
    {
        $now = Carbon::now();
        $userId = $this->createUser('business-owner@example.test');

        $cafeTableId = DB::table('cafe_tables')->insertGetId([
            'table_number' => 1,
            'short_code' => 'T01',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $categoryId = DB::table('menu_categories')->insertGetId([
            'name' => 'Kopi',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $menuId = DB::table('menus')->insertGetId([
            'category_id' => $categoryId,
            'name' => 'Kopi Susu',
            'price' => 20000,
            'cost_price' => 8000,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Biji Kopi',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ingredientBatchId = DB::table('ingredient_batches')->insertGetId([
            'ingredient_id' => $ingredientId,
            'quantity' => 1000,
            'received_at' => $now,
            'batch_code' => 'BATCH-P115-001',
            'allow_expired_usage' => false,
            'initial_quantity' => 1000,
            'total_cost' => 100000,
            'payment_status' => 'paid',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menu_ingredients')->insert([
            'menu_id' => $menuId,
            'ingredient_id' => $ingredientId,
            'quantity_used' => 18,
            'unit' => 'gram',
        ]);

        DB::table('batch_payments')->insert([
            'ingredient_batch_id' => $ingredientBatchId,
            'amount' => 100000,
            'payment_date' => $now,
            'payment_method' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderCode = 'ORD-20261207-0001';
        $receiptToken = (string) Str::uuid();

        $orderId = DB::table('orders')->insertGetId([
            'customer_name' => 'Budi',
            'order_code' => $orderCode,
            'table_id' => $cafeTableId,
            'cashier_id' => $userId,
            'status' => 'completed',
            'order_type' => 'cashier',
            'receipt_token' => $receiptToken,
            'total_amount' => 40000,
            'payment_method' => 'cash',
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderItemId = DB::table('order_items')->insertGetId([
            'order_id' => $orderId,
            'menu_id' => $menuId,
            'item_position' => 0,
            'quantity' => 2,
            'unit_price' => 20000,
            'cost_price' => 8000,
            'subtotal' => 40000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderPaymentId = DB::table('order_payments')->insertGetId([
            'order_id' => $orderId,
            'amount' => 40000,
            'payment_date' => $now,
            'payment_method' => 'cash',
            'cashier_id' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stockAdjustmentId = DB::table('stock_adjustments')->insertGetId([
            'ingredient_id' => $ingredientId,
            'adjustment_type' => 'correction',
            'quantity' => -10,
            'quantity_before' => 1000,
            'quantity_after' => 990,
            'reported_by' => $userId,
            'adjusted_at' => $now,
            'code' => 'ADJ-P115-001',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stockMovementId = DB::table('stock_movements')->insertGetId([
            'ingredient_id' => $ingredientId,
            'ingredient_batch_id' => $ingredientBatchId,
            'order_id' => $orderId,
            'order_item_id' => $orderItemId,
            'stock_adjustment_id' => $stockAdjustmentId,
            'movement_type' => 'sale',
            'quantity_before' => 1000,
            'quantity_change' => -20,
            'quantity_after' => 980,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('stock_reservations')->insert([
            'order_id' => $orderId,
            'menu_id' => $menuId,
            'quantity' => 2,
            'status' => 'consumed',
            'expires_at' => $now,
            'consumed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $dataminingRunId = DB::table('datamining_runs')->insertGetId([
            'type' => 'association',
            'status' => 'completed',
            'parameters' => '{}',
            'payload' => '{}',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $reportExportId = DB::table('report_exports')->insertGetId([
            'user_id' => $userId,
            'report_type' => 'sales',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-07',
            'status' => 'completed',
            'rows' => 1,
            'disk' => 'exports',
            'path' => 'exports/p115.xlsx',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('app_settings')->insert([
            'key' => 'p115.setting',
            'value' => 'on',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_batches')->insert([
            'id' => 'p115-batch',
            'name' => 'P1-15 batch',
            'total_jobs' => 1,
            'pending_jobs' => 0,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'options' => '{}',
            'cancelled_at' => null,
            'created_at' => $now->getTimestamp(),
            'finished_at' => $now->getTimestamp(),
        ]);

        return [
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'receipt_token' => $receiptToken,
            'order_item_id' => $orderItemId,
            'order_payment_id' => $orderPaymentId,
            'stock_movement_id' => $stockMovementId,
            'datamining_run_id' => $dataminingRunId,
            'report_export_id' => $reportExportId,
        ];
    }

    private function createUser(string $email): int
    {
        $now = Carbon::now();

        return DB::table('users')->insertGetId([
            'name' => 'P1-15 User',
            'email' => $email,
            'role' => 'cashier',
            'status' => 'active',
            'password' => 'not-a-real-hash',
            'must_change_password' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
