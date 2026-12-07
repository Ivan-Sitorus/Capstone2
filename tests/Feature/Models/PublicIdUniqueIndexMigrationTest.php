<?php

namespace Tests\Feature\Models;

use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicIdUniqueIndexMigrationTest extends TestCase
{
    private const CONNECTION = 'migration_p211_audit';

    private const MIGRATION = '2026_12_07_000005_add_unique_public_id_indexes';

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

    public function test_fresh_migrate_creates_fourteen_unique_indexes_next_to_the_p204_indexes(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);

        foreach (PublicId::TABLES as $table) {
            $this->assertTrue($schema->hasColumn($table, 'public_id'), "{$table}.public_id is missing");
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_unique', 'unique'),
                "{$table}.{$table}_public_id_unique is missing or not unique",
            );
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_index'),
                "{$table}.{$table}_public_id_index from P2-04 must remain",
            );
        }

        $this->assertTrue($this->migrationIsRecorded());
        $this->assertSame(
            count(glob(database_path('migrations/*.php')) ?: []),
            DB::connection(self::CONNECTION)->table('migrations')->count(),
        );
    }

    public function test_null_guard_aborts_without_recording_the_migration_or_creating_indexes(): void
    {
        $this->migrateFresh();

        $this->rollbackUniqueIndexMigration();

        DB::connection(self::CONNECTION)->table('users')->insert([
            'name' => 'Null Public Id',
            'email' => 'null-public-id@example.test',
            'role' => 'admin',
            'status' => 'active',
            'password' => 'not-a-real-password',
            'must_change_password' => false,
        ]);

        $schema = Schema::connection(self::CONNECTION);

        try {
            $this->artisan('migrate', [
                '--database' => self::CONNECTION,
                '--force' => true,
            ]);
            $this->fail('The NULL guard must abort the unique-index migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('public_ids:backfill', $exception->getMessage());
            $this->assertStringContainsString('users=1', $exception->getMessage());
        }

        $this->assertFalse($this->migrationIsRecorded(), 'A failed NULL guard must not record the migration');

        foreach (PublicId::TABLES as $table) {
            $this->assertFalse(
                $schema->hasIndex($table, $table.'_public_id_unique', 'unique'),
                "{$table} received a unique index despite NULL public_id",
            );
        }

        $this->artisan('public_ids:backfill')->assertExitCode(0);
        $this->artisan('public_ids:verify')->assertExitCode(0);

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($this->migrationIsRecorded());

        foreach (PublicId::TABLES as $table) {
            $this->assertTrue($schema->hasIndex($table, $table.'_public_id_unique', 'unique'));
        }
    }

    public function test_partial_failure_and_rerun_are_idempotent(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);
        $connection = DB::connection(self::CONNECTION);

        // Simulate a partial run: the migration was not recorded but 13
        // unique indexes already exist and one is missing.
        $connection->table('migrations')->where('migration', self::MIGRATION)->delete();
        $schema->table('users', function ($table): void {
            $table->dropUnique('users_public_id_unique');
        });

        $this->assertFalse($schema->hasIndex('users', 'users_public_id_unique', 'unique'));

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($schema->hasIndex('users', 'users_public_id_unique', 'unique'));

        // Re-run the migration's up() after deleting its history row: every
        // index already exists, so it must no-op and still record cleanly.
        $connection->table('migrations')->where('migration', self::MIGRATION)->delete();

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        foreach (PublicId::TABLES as $table) {
            $this->assertTrue($schema->hasIndex($table, $table.'_public_id_unique', 'unique'));
        }

        $this->assertTrue($this->migrationIsRecorded());
    }

    public function test_down_drops_fourteen_unique_indexes_and_keeps_columns_and_p204_indexes(): void
    {
        $this->migrateFresh();

        $this->rollbackUniqueIndexMigration();

        $schema = Schema::connection(self::CONNECTION);

        foreach (PublicId::TABLES as $table) {
            $this->assertFalse(
                $schema->hasIndex($table, $table.'_public_id_unique', 'unique'),
                "{$table}.{$table}_public_id_unique was not dropped",
            );
            $this->assertTrue($schema->hasColumn($table, 'public_id'), "{$table}.public_id must stay");
            $this->assertTrue(
                $schema->hasIndex($table, $table.'_public_id_index'),
                "{$table}.{$table}_public_id_index must stay after down()",
            );
        }

        $this->assertFalse($this->migrationIsRecorded());

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($schema->hasIndex('users', 'users_public_id_unique', 'unique'));
        $this->assertTrue($this->migrationIsRecorded());
    }

    private function migrateFresh(): void
    {
        $this->useTempSqliteDatabase();

        $this->artisan('migrate:fresh', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);
    }

    private function rollbackUniqueIndexMigration(): void
    {
        // The unique-index migration is no longer the last file in
        // database/migrations; later schema migrations were added after it.
        // Roll back a step window that starts at this migration, but limit the
        // path to this file so the later migrations stay applied and recorded.
        $steps = DB::connection(self::CONNECTION)
            ->table('migrations')
            ->where('migration', '>=', self::MIGRATION)
            ->count();

        $this->assertGreaterThanOrEqual(1, $steps, 'Migration target tidak ditemukan pada tabel migrations.');

        $this->artisan('migrate:rollback', [
            '--database' => self::CONNECTION,
            '--path' => ['database/migrations/'.self::MIGRATION.'.php'],
            '--step' => $steps,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($this->migrationIsRecorded());
    }

    private function migrationIsRecorded(): bool
    {
        return DB::connection(self::CONNECTION)
            ->table('migrations')
            ->where('migration', self::MIGRATION)
            ->exists();
    }

    private function useTempSqliteDatabase(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'minepos_p211_');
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
        DB::setDefaultConnection(self::CONNECTION);
    }
}
