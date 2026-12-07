<?php

namespace Tests\Feature\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-01/P2-03: fresh databases must run the 23 create-only baseline
 * migrations plus the additive schema migrations, and never the archived
 * data migrations.
 */
class CreateOnlyMigrationsTest extends TestCase
{
    private const CONNECTION = 'migration_audit';

    private const ADDITIVE_MIGRATION = '2026_12_07_000001_add_missing_foreign_key_and_filament_query_indexes';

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

        $this->assertCount(24, $expected);
        $this->assertSame($expected, $ran);
        $this->assertCount(23, $baseline);
        $this->assertContains(self::ADDITIVE_MIGRATION, $ran);
        $this->assertSame([], array_values(array_intersect($ran, self::ARCHIVED_MIGRATIONS)));

        foreach ($baseline as $migration) {
            $this->assertStringStartsWith('create_', substr($migration, 18));
        }

        $this->assertSame('add_missing_foreign_key_and_filament_query_indexes', substr(self::ADDITIVE_MIGRATION, 18));

        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('users'));
        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('ingredient_batches'));
    }

    public function test_rollback_step_one_reverses_the_additive_migration_and_remigrates(): void
    {
        $this->useTempSqliteDatabase();

        $this->artisan('migrate:fresh', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->artisan('migrate:rollback', [
            '--database' => self::CONNECTION,
            '--step' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        // `--step=1` rolls back one migration, not one batch: the additive
        // index migration is the newest file, so the 23 baselines remain.
        $schema = Schema::connection(self::CONNECTION);

        $this->assertSame(
            23,
            DB::connection(self::CONNECTION)->table('migrations')->count(),
        );
        $this->assertFalse(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', self::ADDITIVE_MIGRATION)
                ->exists(),
        );
        $this->assertFalse($schema->hasIndex('menus', 'menus_category_id_index'));
        $this->assertTrue($schema->hasTable('password_recovery_codes'));
        $this->assertTrue($schema->hasTable('users'));

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertSame(
            24,
            DB::connection(self::CONNECTION)->table('migrations')->count(),
        );
        $this->assertTrue($schema->hasIndex('menus', 'menus_category_id_index'));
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
