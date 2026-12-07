<?php

namespace Tests\Feature\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-01/P2-03/P2-11/P9-02: fresh databases must run the 23 create-only
 * baseline migrations plus the six additive schema migrations, and never the
 * archived data migrations.
 */
class CreateOnlyMigrationsTest extends TestCase
{
    private const CONNECTION = 'migration_audit';

    private const ADDITIVE_MIGRATION = '2026_12_07_000001_add_missing_foreign_key_and_filament_query_indexes';

    private const PREVIOUS_ADDITIVE_MIGRATION = '2026_12_07_000005_add_unique_public_id_indexes';

    private const LATEST_ADDITIVE_MIGRATION = '2026_12_07_000006_add_expires_at_to_password_recovery_codes_table';

    /** @var list<string> */
    private const PUBLIC_ID_TABLES = [
        'users',
        'menu_categories',
        'menus',
        'ingredients',
        'ingredient_batches',
        'orders',
        'order_items',
        'order_payments',
        'batch_payments',
        'stock_adjustments',
        'stock_movements',
        'cashier_histories',
        'datamining_runs',
        'report_exports',
    ];

    /** @var list<string> */
    private const ARCHIVED_MIGRATIONS = [
        '2026_10_30_000001_normalize_ingredient_batch_codes',
        '2026_10_31_000001_rebrand_persisted_posmine_to_minepos',
        '2026_10_31_000002_backfill_menu_ingredient_units',
    ];

    private ?string $databasePath = null;

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);

        if ($this->databasePath !== null) {
            foreach ([$this->databasePath, $this->databasePath.'-wal', $this->databasePath.'-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        parent::tearDown();
    }

    public function test_migrate_fresh_on_temp_sqlite_runs_23_baseline_and_additive_migrations(): void
    {
        $this->useTempSqliteDatabase();

        $this->artisan('migrate:fresh', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $ran = DB::connection(self::CONNECTION)
            ->table('migrations')
            ->orderBy('migration')
            ->pluck('migration')
            ->all();

        $expected = $this->activeMigrationNames();
        $baseline = array_values(array_filter(
            $ran,
            static fn (string $migration): bool => str_starts_with($migration, '2026_06_28_'),
        ));

        $this->assertCount(29, $expected);
        $this->assertSame($expected, $ran);
        $this->assertCount(23, $baseline);
        $this->assertContains(self::ADDITIVE_MIGRATION, $ran);
        $this->assertContains(self::LATEST_ADDITIVE_MIGRATION, $ran);
        $this->assertSame([], array_values(array_intersect($ran, self::ARCHIVED_MIGRATIONS)));

        foreach ($baseline as $migration) {
            $this->assertStringStartsWith('create_', substr($migration, 18));
        }

        $this->assertSame('add_missing_foreign_key_and_filament_query_indexes', substr(self::ADDITIVE_MIGRATION, 18));

        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('users'));
        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('ingredient_batches'));
    }

    public function test_rollback_step_one_reverses_the_latest_additive_migration_and_remigrates(): void
    {
        $this->useTempSqliteDatabase();

        $expectedCount = count($this->activeMigrationNames());

        $this->artisan('migrate:fresh', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->artisan('migrate:rollback', [
            '--database' => self::CONNECTION,
            '--step' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        // `--step=1` rolls back one migration, not one batch: the newest file
        // is the P9-02 recovery expiry migration, so the 23 baselines, the
        // earlier additive migrations (including the P2-11 unique public_id
        // indexes), and the P2-04 public_id columns remain.
        $schema = Schema::connection(self::CONNECTION);
        $connection = DB::connection(self::CONNECTION);

        $this->assertSame($expectedCount - 1, $connection->table('migrations')->count());
        $this->assertFalse(
            $connection->table('migrations')
                ->where('migration', self::LATEST_ADDITIVE_MIGRATION)
                ->exists(),
        );
        $this->assertTrue(
            $connection->table('migrations')
                ->where('migration', self::PREVIOUS_ADDITIVE_MIGRATION)
                ->exists(),
        );

        $this->assertFalse($schema->hasColumn('password_recovery_codes', 'expires_at'));
        $this->assertFalse(
            $schema->hasIndex('password_recovery_codes', 'password_recovery_codes_user_id_expires_at_index'),
        );

        foreach (self::PUBLIC_ID_TABLES as $table) {
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_unique', 'unique'),
                "{$table}.{$table}_public_id_unique from P2-11 must survive the P9-02 rollback",
            );
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_index'),
                "{$table}.{$table}_public_id_index from P2-04 must survive the P9-02 rollback",
            );
            $this->assertTrue(
                $schema->hasColumn($table, 'public_id'),
                "{$table}.public_id from P2-04 must survive the P9-02 rollback",
            );
        }

        $this->assertTrue($schema->hasIndex('users', 'users_email_lower_unique', 'unique'));
        $this->assertTrue($schema->hasColumn('app_settings', 'schema_version'));
        $this->assertTrue($schema->hasIndex('menus', 'menus_category_id_index'));
        $this->assertTrue($schema->hasTable('audit_events'));
        $this->assertTrue($schema->hasTable('password_recovery_codes'));

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertSame($expectedCount, $connection->table('migrations')->count());
        $this->assertTrue(
            $connection->table('migrations')
                ->where('migration', self::LATEST_ADDITIVE_MIGRATION)
                ->exists(),
        );

        foreach (self::PUBLIC_ID_TABLES as $table) {
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_unique', 'unique'),
                "{$table}.{$table}_public_id_unique must be restored by the remigrate",
            );
        }

        $this->assertTrue($schema->hasIndex('menus', 'menus_category_id_index'));
        $this->assertTrue($schema->hasIndex('users', 'users_email_lower_unique', 'unique'));
        $this->assertTrue($schema->hasColumn('app_settings', 'schema_version'));
        $this->assertTrue($schema->hasColumn('password_recovery_codes', 'expires_at'));
        $this->assertTrue(
            $schema->hasIndex('password_recovery_codes', 'password_recovery_codes_user_id_expires_at_index'),
        );
    }

    private function useTempSqliteDatabase(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'minepos_p2_');
        $this->assertNotFalse($path, 'Gagal membuat file SQLite sementara.');
        $this->databasePath = $path;

        config([
            'database.connections.'.self::CONNECTION => [
                'driver' => 'sqlite',
                'database' => $path,
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => 5000,
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
                'transaction_mode' => 'IMMEDIATE',
            ],
        ]);

        DB::purge(self::CONNECTION);
    }

    /** @return list<string> */
    private function activeMigrationNames(): array
    {
        $names = array_map(
            static fn (string $path): string => basename($path, '.php'),
            glob(database_path('migrations/*.php')) ?: [],
        );

        sort($names);

        return $names;
    }
}
