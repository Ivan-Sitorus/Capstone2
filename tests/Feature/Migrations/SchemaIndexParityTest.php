<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-03: the additive migration must close the foreign-key index gaps and
 * support the main Filament queries without touching the baseline tables.
 */
class SchemaIndexParityTest extends TestCase
{
    private const CONNECTION = 'migration_index_audit';

    private const ADDITIVE_MIGRATION = '2026_12_07_000001_add_missing_foreign_key_and_filament_query_indexes';

    /** @var array<string, list<string>> */
    private const EXPECTED_INDEXES = [
        'menus' => [
            'menus_category_id_index',
            'menus_status_index',
            'menus_deleted_at_name_index',
        ],
        'menu_ingredients' => [
            'menu_ingredients_ingredient_id_index',
        ],
        'orders' => [
            'orders_table_id_index',
            'orders_processed_by_index',
        ],
        'order_payments' => [
            'order_payments_cashier_id_index',
        ],
        'stock_adjustments' => [
            'stock_adjustments_reported_by_index',
            'stock_adjustments_adjusted_at_index',
        ],
        'stock_movements' => [
            'stock_movements_ingredient_batch_id_index',
            'stock_movements_order_item_id_index',
            'stock_movements_stock_adjustment_id_index',
        ],
        'cashier_histories' => [
            'cashier_histories_started_at_index',
        ],
        'users' => [
            'users_created_at_index',
            'users_role_status_index',
        ],
    ];

    /** @var list<string> */
    private const TABLES_WITH_FOREIGN_KEYS = [
        'batch_payments',
        'cashier_histories',
        'ingredient_batches',
        'menu_ingredients',
        'menus',
        'order_items',
        'order_payments',
        'orders',
        'password_recovery_codes',
        'report_exports',
        'stock_adjustments',
        'stock_movements',
        'stock_reservations',
    ];

    /** @var list<array{0: string, 1: string}> */
    private const REQUIRED_UNIQUE_INDEXES = [
        ['users', 'users_email_unique'],
        ['orders', 'orders_order_code_unique'],
        ['orders', 'orders_receipt_token_unique'],
        ['ingredient_batches', 'ingredient_batches_batch_code_unique'],
        ['stock_adjustments', 'stock_adjustments_code_unique'],
        ['app_settings', 'app_settings_key_unique'],
        ['menu_ingredients', 'menu_ingredients_menu_id_ingredient_id_unique'],
        ['stock_reservations', 'stock_reservations_order_id_menu_id_unique'],
        ['cafe_tables', 'cafe_tables_table_number_unique'],
        ['cafe_tables', 'cafe_tables_short_code_unique'],
    ];

    /** @var array<string, array{0: string, 1: list<string>}> */
    private const QUERY_PLAN_ASSERTIONS = [
        'orders list: status filter + created_at sort' => [
            "SELECT * FROM orders WHERE status = 'pending' ORDER BY created_at DESC LIMIT 25",
            ['orders_status_created_at_index'],
        ],
        'receivables: pay-later/unpaid + created_at sort' => [
            "SELECT * FROM orders WHERE (payment_method = 'pay_later' OR status = 'unpaid') ORDER BY created_at DESC LIMIT 25",
            [
                'orders_created_at_index',
                'orders_payment_method_status_created_at_index',
                'orders_status_order_type_created_at_index',
            ],
        ],
        'menus list: default name sort under soft deletes' => [
            'SELECT * FROM menus WHERE deleted_at IS NULL ORDER BY name ASC LIMIT 25',
            ['menus_deleted_at_name_index'],
        ],
        'menus list: category filter' => [
            'SELECT * FROM menus WHERE category_id = 7 AND deleted_at IS NULL LIMIT 25',
            ['menus_category_id_index'],
        ],
        'menus list: status filter counts' => [
            'SELECT status, COUNT(*) FROM menus WHERE deleted_at IS NULL GROUP BY status',
            ['menus_status_index'],
        ],
        'menus list: ingredient relationship filter' => [
            'SELECT * FROM menus WHERE deleted_at IS NULL AND EXISTS (SELECT 1 FROM menu_ingredients WHERE menu_ingredients.menu_id = menus.id AND menu_ingredients.ingredient_id = 42) ORDER BY name ASC LIMIT 25',
            ['menu_ingredients_menu_id_ingredient_id_unique'],
        ],
        'stock list: nearest expiry per ingredient' => [
            'SELECT MIN(expiry_date) FROM ingredient_batches WHERE ingredient_id = 42 AND quantity > 0 AND expiry_date IS NOT NULL',
            ['ingredient_batches_ingredient_id_expiry_date_index'],
        ],
        'stock history: ingredient + created_at sort' => [
            'SELECT * FROM stock_movements WHERE ingredient_id = 42 ORDER BY created_at DESC LIMIT 25',
            ['stock_movements_ingredient_id_created_at_index'],
        ],
        'stock adjustments list: default adjusted_at sort' => [
            'SELECT * FROM stock_adjustments ORDER BY adjusted_at DESC LIMIT 25',
            ['stock_adjustments_adjusted_at_index'],
        ],
        'cashier histories list: default started_at sort' => [
            'SELECT * FROM cashier_histories ORDER BY started_at DESC LIMIT 25',
            ['cashier_histories_started_at_index'],
        ],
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

    public function test_additive_migration_closes_fk_index_gaps_and_adds_query_indexes(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);

        foreach (self::EXPECTED_INDEXES as $table => $indexes) {
            foreach ($indexes as $index) {
                $this->assertTrue(
                    $schema->hasIndex($table, $index),
                    "Missing additive index {$table}.{$index}",
                );
            }
        }

        $this->assertSame(
            count(glob(database_path('migrations/*.php')) ?: []),
            DB::connection(self::CONNECTION)->table('migrations')->count(),
            'All active migrations (23 create-only baselines plus additive schema migrations) must be recorded',
        );
        $this->assertTrue(
            DB::connection(self::CONNECTION)->table('migrations')
                ->where('migration', self::ADDITIVE_MIGRATION)
                ->exists(),
        );

        $this->assertEveryForeignKeyChildColumnHasAnIndex($schema);
    }

    public function test_required_unique_constraints_and_foreign_key_check(): void
    {
        $this->migrateFresh();

        $schema = Schema::connection(self::CONNECTION);

        foreach (self::REQUIRED_UNIQUE_INDEXES as [$table, $index]) {
            $this->assertTrue(
                $schema->hasIndex($table, $index, 'unique'),
                "Missing required unique constraint {$table}.{$index}",
            );
        }

        $violations = DB::connection(self::CONNECTION)->select('PRAGMA foreign_key_check');

        $this->assertSame([], $violations, 'PRAGMA foreign_key_check must be empty');
    }

    public function test_ten_main_queries_have_an_explain_query_plan_index(): void
    {
        $this->migrateFresh();

        $this->seedMenusForPlannerStatistics();

        foreach (self::QUERY_PLAN_ASSERTIONS as $label => [$sql, $expectedIndexes]) {
            $plan = DB::connection(self::CONNECTION)->select('EXPLAIN QUERY PLAN '.$sql);
            $details = implode(' | ', array_map(
                static fn (object $row): string => (string) $row->detail,
                $plan,
            ));

            $used = array_values(array_filter(
                $expectedIndexes,
                static fn (string $index): bool => str_contains($details, $index),
            ));

            $this->assertNotSame(
                [],
                $used,
                "{$label} did not use one of ".implode(', ', $expectedIndexes).": {$details}",
            );
        }
    }

    private function assertEveryForeignKeyChildColumnHasAnIndex(Builder $schema): void
    {
        foreach (self::TABLES_WITH_FOREIGN_KEYS as $table) {
            $leadingColumns = [];

            foreach ($schema->getIndexes($table) as $index) {
                if ($index['columns'] !== []) {
                    $leadingColumns[$index['columns'][0]] = true;
                }
            }

            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                $column = $foreignKey['columns'][0];

                $this->assertArrayHasKey(
                    $column,
                    $leadingColumns,
                    "Foreign key child column {$table}.{$column} has no index",
                );
            }
        }
    }

    private function seedMenusForPlannerStatistics(): void
    {
        $connection = DB::connection(self::CONNECTION);

        $categories = [];
        $menus = [];

        for ($i = 1; $i <= 20; $i++) {
            $categories[] = ['id' => $i, 'name' => "Category {$i}"];
        }

        for ($i = 1; $i <= 50; $i++) {
            $menus[] = [
                'id' => $i,
                'category_id' => ($i % 20) + 1,
                'name' => "Menu {$i}",
                'price' => 10000 + $i,
                'status' => $i % 5 === 0 ? 'inactive' : 'active',
            ];
        }

        $connection->table('menu_categories')->insert($categories);
        $connection->table('menus')->insert($menus);
        $connection->statement('ANALYZE');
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
        $path = tempnam(sys_get_temp_dir(), 'minepos_p203_');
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
}
