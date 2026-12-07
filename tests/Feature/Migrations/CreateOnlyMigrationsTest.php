<?php

namespace Tests\Feature\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-01: fresh databases must run exactly the 23 create-only baseline
 * migrations and never the archived data migrations.
 */
class CreateOnlyMigrationsTest extends TestCase
{
    private const CONNECTION = 'migration_audit';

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

    public function test_migrate_fresh_on_temp_sqlite_runs_only_23_create_only_migrations(): void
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

        $this->assertCount(23, $expected);
        $this->assertSame($expected, $ran);
        $this->assertSame([], array_values(array_intersect($ran, self::ARCHIVED_MIGRATIONS)));

        foreach ($ran as $migration) {
            $this->assertStringStartsWith('2026_06_28_', $migration);
            $this->assertStringStartsWith('create_', substr($migration, 18));
        }

        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('users'));
        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('ingredient_batches'));
    }

    public function test_rollback_step_one_reverses_one_create_only_migration(): void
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

        // `--step=1` rolls back one migration, not one batch.
        $this->assertSame(
            22,
            DB::connection(self::CONNECTION)->table('migrations')->count(),
        );
        $this->assertFalse(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', '2026_06_28_000023_create_password_recovery_codes')
                ->exists(),
        );
        $this->assertFalse(Schema::connection(self::CONNECTION)->hasTable('password_recovery_codes'));
        $this->assertTrue(Schema::connection(self::CONNECTION)->hasTable('users'));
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
