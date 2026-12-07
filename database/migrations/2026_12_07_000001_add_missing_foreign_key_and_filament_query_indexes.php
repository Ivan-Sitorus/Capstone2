<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-03: additive index parity for the 23 create-only baseline migrations.
 *
 * SQLite does not create an index for a foreign-key child column. This
 * migration adds the missing child indexes plus the indexes used by the main
 * Filament lists and stock queries. It only creates indexes: no column is
 * added, dropped, renamed, or changed and no row is written.
 *
 * Every index is guarded so a partially applied run can be retried safely.
 */
return new class extends Migration
{
    /**
     * Index name => [table, columns]. Explicit names keep the migration
     * idempotent and make the down() path precise.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const INDEXES = [
        // Foreign-key child indexes (SQLite has no implicit FK index).
        'menus_category_id_index' => ['menus', ['category_id']],
        'menu_ingredients_ingredient_id_index' => ['menu_ingredients', ['ingredient_id']],
        'orders_table_id_index' => ['orders', ['table_id']],
        'orders_processed_by_index' => ['orders', ['processed_by']],
        'order_payments_cashier_id_index' => ['order_payments', ['cashier_id']],
        'stock_adjustments_reported_by_index' => ['stock_adjustments', ['reported_by']],
        'stock_movements_ingredient_batch_id_index' => ['stock_movements', ['ingredient_batch_id']],
        'stock_movements_order_item_id_index' => ['stock_movements', ['order_item_id']],
        'stock_movements_stock_adjustment_id_index' => ['stock_movements', ['stock_adjustment_id']],

        // Filament menu screen: status filter/grouping and default name sort
        // with the SoftDeletes predicate.
        'menus_status_index' => ['menus', ['status']],
        'menus_deleted_at_name_index' => ['menus', ['deleted_at', 'name']],

        // Filament list default sorts.
        'cashier_histories_started_at_index' => ['cashier_histories', ['started_at']],
        'stock_adjustments_adjusted_at_index' => ['stock_adjustments', ['adjusted_at']],
        'users_created_at_index' => ['users', ['created_at']],

        // User screen: role/status filters and the last-active-admin guard.
        'users_role_status_index' => ['users', ['role', 'status']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (Schema::hasIndex($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => [$table]) {
            if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropIndex($name);
            });
        }
    }
};
