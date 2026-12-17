<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-04/P2-11/P9-02: additive schema for public ids, terminal identity, rate
 * limits, audit events, idempotency keys, schema version, case-insensitive
 * email, the unique public_id indexes added by P2-11, and the recovery-code
 * expiry column added by P9-02.
 *
 * These tests migrate a temporary SQLite file; they do not use seeders and do
 * not write any data except the two users needed to prove the unique index.
 */
class P204AdditiveSchemaTest extends TestCase
{
    private const CONNECTION = 'migration_p204_audit';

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
    private const P204_MIGRATIONS = [
        '2026_12_07_000002_add_public_ids_and_order_identity_columns',
        '2026_12_07_000003_create_operational_schema_tables',
        '2026_12_07_000004_add_schema_version_and_case_insensitive_email_index',
    ];

    private const P211_MIGRATION = '2026_12_07_000005_add_unique_public_id_indexes';

    private const P902_MIGRATION = '2026_12_07_000006_add_expires_at_to_password_recovery_codes_table';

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

    public function test_fresh_migration_applies_p204_schema_over_baseline(): void
    {
        $this->migrateFresh();

        $applied = DB::connection(self::CONNECTION)
            ->table('migrations')
            ->orderBy('migration')
            ->pluck('migration')
            ->all();

        $expected = $this->activeMigrationNames();

        $this->assertCount(29, $expected);
        $this->assertSame($expected, $applied);
        $this->assertCount(23, array_filter(
            $applied,
            static fn (string $migration): bool => str_starts_with($migration, '2026_06_28_'),
        ));

        foreach (self::P204_MIGRATIONS as $migration) {
            $this->assertContains($migration, $applied);
        }

        $this->assertContains(self::P211_MIGRATION, $applied);
    }

    public function test_public_id_is_a_nullable_column_with_non_unique_and_unique_indexes_on_fourteen_tables(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);

        foreach (self::PUBLIC_ID_TABLES as $table) {
            $this->assertTrue($schema->hasColumn($table, 'public_id'), "{$table}.public_id is missing");

            $column = $schema->getColumn($table, 'public_id');
            $this->assertTrue($column['nullable'], "{$table}.public_id must stay nullable");
            $this->assertSame('varchar', $column['type_name']);

            $nonUniqueIndex = $table.'_public_id_index';
            $this->assertTrue($schema->hasIndex($table, $nonUniqueIndex), "{$table}.{$nonUniqueIndex} is missing");
            $this->assertFalse(
                $schema->hasIndex($table, $nonUniqueIndex, 'unique'),
                "{$table}.{$nonUniqueIndex} must stay non-unique",
            );

            $uniqueIndex = $table.'_public_id_unique';
            $this->assertTrue(
                $schema->hasIndex($table, $uniqueIndex, 'unique'),
                "{$table}.{$uniqueIndex} must be a unique index after P2-11",
            );

            $publicIdIndexes = array_values(array_filter(
                $schema->getIndexes($table),
                static fn (array $tableIndex): bool => $tableIndex['columns'] === ['public_id'],
            ));

            $this->assertCount(2, $publicIdIndexes, "{$table} must have exactly two public_id indexes");
            $this->assertSame(
                [$nonUniqueIndex, $uniqueIndex],
                array_map(
                    static fn (array $tableIndex): string => $tableIndex['name'],
                    collect($publicIdIndexes)->sortBy('name')->values()->all(),
                ),
                "{$table} must keep the P2-04 non-unique index and add the P2-11 unique index",
            );
            $this->assertSame(
                [false, true],
                collect($publicIdIndexes)->sortBy('name')->pluck('unique')->values()->all(),
                "{$table} public_id indexes must be one non-unique and one unique",
            );
        }
    }

    public function test_orders_gets_terminal_code_index_and_device_id(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);

        $terminalCode = $schema->getColumn('orders', 'terminal_code');
        $this->assertSame('varchar', $terminalCode['type_name']);
        $this->assertTrue($terminalCode['nullable']);

        $deviceId = $schema->getColumn('orders', 'device_id');
        $this->assertSame('varchar', $deviceId['type_name']);
        $this->assertTrue($deviceId['nullable']);

        $this->assertTrue($schema->hasIndex('orders', 'orders_terminal_code_index'));
        $this->assertFalse($schema->hasIndex('orders', 'orders_terminal_code_index', 'unique'));
    }

    public function test_rate_limits_audit_events_and_idempotency_keys_schema(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);
        $connection = DB::connection(self::CONNECTION);

        $this->assertTrue($schema->hasTable('rate_limits'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'key'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'scope'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'attempts'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'expires_at'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'created_at'));
        $this->assertTrue($schema->hasColumn('rate_limits', 'updated_at'));
        $this->assertTrue($schema->hasIndex('rate_limits', 'rate_limits_key_scope_unique', 'unique'));
        $this->assertTrue($schema->hasIndex('rate_limits', 'rate_limits_expires_at_index'));

        $this->assertTrue($schema->hasTable('audit_events'));
        foreach ([
            'occurred_at',
            'event',
            'actor_id',
            'subject_type',
            'subject_id',
            'ip',
            'user_agent',
            'request_id',
            'context',
        ] as $column) {
            $this->assertTrue($schema->hasColumn('audit_events', $column), "audit_events.{$column} is missing");
        }

        $this->assertSame('text', $schema->getColumn('audit_events', 'context')['type_name']);
        $this->assertTrue($schema->getColumn('audit_events', 'context')['nullable']);
        $this->assertSame('datetime', $schema->getColumn('audit_events', 'occurred_at')['type_name']);

        foreach ([
            'audit_events_occurred_at_index',
            'audit_events_event_index',
            'audit_events_actor_id_index',
            'audit_events_subject_index',
            'audit_events_request_id_index',
        ] as $index) {
            $this->assertTrue($schema->hasIndex('audit_events', $index), "audit_events.{$index} is missing");
        }

        $this->assertTrue($schema->hasTable('idempotency_keys'));
        foreach ([
            'key',
            'scope',
            'request_hash',
            'response_code',
            'response_body',
            'expires_at',
            'created_at',
            'updated_at',
        ] as $column) {
            $this->assertTrue($schema->hasColumn('idempotency_keys', $column), "idempotency_keys.{$column} is missing");
        }

        $this->assertTrue($schema->hasIndex('idempotency_keys', 'idempotency_keys_key_scope_unique', 'unique'));
        $this->assertTrue($schema->hasIndex('idempotency_keys', 'idempotency_keys_expires_at_index'));

        $this->assertSame([], $connection->select('PRAGMA foreign_key_check'), 'Foreign key check must be empty');
    }

    public function test_app_settings_schema_version_is_a_nullable_integer(): void
    {
        $this->migrateFresh();

        $column = Schema::connection(self::CONNECTION)->getColumn('app_settings', 'schema_version');

        $this->assertSame('integer', $column['type_name']);
        $this->assertTrue($column['nullable']);
        $this->assertNull($column['default']);
    }

    public function test_users_email_is_case_insensitively_unique(): void
    {
        $this->migrateFresh();

        $connection = DB::connection(self::CONNECTION);
        $schema = Schema::connection(self::CONNECTION);

        $this->assertTrue($schema->hasIndex('users', 'users_email_lower_unique', 'unique'));

        $insert = static function (string $email) use ($connection): void {
            $connection->table('users')->insert([
                'name' => 'Schema Test',
                'email' => $email,
                'role' => 'admin',
                'status' => 'active',
                'password' => 'not-a-real-password',
                'must_change_password' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        $insert('Admin@Example.com');

        try {
            $insert('admin@example.com');
            $this->fail('Inserting a case-insensitive duplicate email must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsStringIgnoringCase('unique', $exception->getMessage());
        }

        $this->assertSame(1, $connection->table('users')->count());
        $this->assertSame('Admin@Example.com', $connection->table('users')->value('email'));
    }

    public function test_declared_string_lengths_match_the_public_id_contract(): void
    {
        $contents = (string) file_get_contents(
            database_path('migrations/2026_12_07_000002_add_public_ids_and_order_identity_columns.php'),
        );

        $this->assertStringContainsString("string('public_id', 36)->nullable()", $contents);
        $this->assertStringContainsString("string('terminal_code', 16)->nullable()", $contents);
        $this->assertStringContainsString("string('device_id', 64)->nullable()", $contents);
    }

    public function test_p204_migrations_are_schema_only_and_guarded(): void
    {
        $guardAssertions = [
            '2026_12_07_000002_add_public_ids_and_order_identity_columns' => [
                'Schema::hasTable',
                'Schema::hasColumn',
                'Schema::hasIndex',
            ],
            '2026_12_07_000003_create_operational_schema_tables' => [
                'Schema::hasTable',
            ],
            '2026_12_07_000004_add_schema_version_and_case_insensitive_email_index' => [
                'Schema::hasTable',
                'Schema::hasColumn',
                'Schema::hasIndex',
            ],
        ];

        foreach (self::P204_MIGRATIONS as $migration) {
            $contents = (string) file_get_contents(database_path('migrations/'.$migration.'.php'));

            foreach ([
                'DB::statement',
                'DB::unprepared',
                'Schema::disableForeignKeyConstraints',
                'Storage::',
                'Cache::',
                'Http::',
                'Artisan::call',
                '->insert(',
                '->update(',
                '->delete(',
                'public_id_unique',
            ] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $contents, "{$migration} contains {$forbidden}");
            }

            foreach ($guardAssertions[$migration] as $guard) {
                $this->assertStringContainsString($guard, $contents, "{$migration} is missing {$guard}");
            }
        }
    }

    public function test_p204_and_p211_migrations_roll_back_and_reapply(): void
    {
        $this->migrateFresh();

        // Five additive migrations sit above the baseline: P2-04 adds the
        // nullable public_id columns and non-unique indexes, P2-11 adds the
        // unique ones, and P9-02 adds the recovery-code expiry column. All
        // five must roll back before every public_id artifact is gone.
        $this->artisan('migrate:rollback', [
            '--database' => self::CONNECTION,
            '--step' => count(self::P204_MIGRATIONS) + 2,
            '--force' => true,
        ])->assertExitCode(0);

        $schema = Schema::connection(self::CONNECTION);

        $this->assertFalse(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', self::P211_MIGRATION)
                ->exists(),
        );
        $this->assertFalse(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', self::P902_MIGRATION)
                ->exists(),
        );

        foreach (self::PUBLIC_ID_TABLES as $table) {
            $this->assertFalse($schema->hasColumn($table, 'public_id'));
            $this->assertFalse($schema->hasIndex($table, $table.'_public_id_index'));
            $this->assertFalse($schema->hasIndex($table, $table.'_public_id_unique', 'unique'));
        }

        $this->assertFalse($schema->hasColumn('password_recovery_codes', 'expires_at'));
        $this->assertFalse(
            $schema->hasIndex('password_recovery_codes', 'password_recovery_codes_user_id_expires_at_index'),
        );

        $this->assertFalse($schema->hasColumn('orders', 'terminal_code'));
        $this->assertFalse($schema->hasColumn('orders', 'device_id'));
        $this->assertFalse($schema->hasTable('rate_limits'));
        $this->assertFalse($schema->hasTable('audit_events'));
        $this->assertFalse($schema->hasTable('idempotency_keys'));
        $this->assertFalse($schema->hasColumn('app_settings', 'schema_version'));
        $this->assertFalse($schema->hasIndex('users', 'users_email_lower_unique'));

        $this->artisan('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', self::P211_MIGRATION)
                ->exists(),
        );

        foreach (self::PUBLIC_ID_TABLES as $table) {
            $this->assertTrue($schema->hasColumn($table, 'public_id'));
            $this->assertTrue($schema->hasIndex($table, $table.'_public_id_index'));
            $this->assertTrue($schema->hasIndex($table, $table.'_public_id_unique', 'unique'));
        }

        $this->assertTrue($schema->hasTable('audit_events'));
        $this->assertTrue($schema->hasColumn('app_settings', 'schema_version'));
        $this->assertTrue($schema->hasIndex('users', 'users_email_lower_unique', 'unique'));
        $this->assertTrue($schema->hasColumn('password_recovery_codes', 'expires_at'));
        $this->assertTrue(
            $schema->hasIndex('password_recovery_codes', 'password_recovery_codes_user_id_expires_at_index'),
        );
    }

    private function migrateFresh(): void
    {
        $this->useTempSqliteDatabase();

        $this->artisan('migrate:fresh', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ])->assertExitCode(0);
    }

    private function useTempSqliteDatabase(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'minepos_p204_');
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
