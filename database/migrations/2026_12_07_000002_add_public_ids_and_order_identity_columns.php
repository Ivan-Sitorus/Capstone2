<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-04 (Release A): additive public_id columns and order terminal identity.
 *
 * `public_id` is a nullable UUID v4 (36 characters) on the 14 business tables.
 * This migration only creates the column and a NON-unique index. The unique
 * index is a separate P2-11 migration that runs only after the
 * `public_ids:backfill` command has filled every row. No row is read or
 * written here; the column stays nullable so the table is never rebuilt.
 *
 * Every operation is guarded so a partially applied run can be retried.
 */
return new class extends Migration
{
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

    public function up(): void
    {
        foreach (self::PUBLIC_ID_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('public_id', 36)->nullable();
                });
            }

            $index = $tableName.'_public_id_index';

            if (! Schema::hasIndex($tableName, $index)) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->index('public_id', $index);
                });
            }
        }

        if (Schema::hasTable('orders')) {
            if (! Schema::hasColumn('orders', 'terminal_code')) {
                Schema::table('orders', function (Blueprint $table): void {
                    $table->string('terminal_code', 16)->nullable();
                });
            }

            if (! Schema::hasColumn('orders', 'device_id')) {
                Schema::table('orders', function (Blueprint $table): void {
                    $table->string('device_id', 64)->nullable();
                });
            }

            if (! Schema::hasIndex('orders', 'orders_terminal_code_index')) {
                Schema::table('orders', function (Blueprint $table): void {
                    $table->index('terminal_code', 'orders_terminal_code_index');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            if (Schema::hasIndex('orders', 'orders_terminal_code_index')) {
                Schema::table('orders', function (Blueprint $table): void {
                    $table->dropIndex('orders_terminal_code_index');
                });
            }

            foreach (['terminal_code', 'device_id'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    Schema::table('orders', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        foreach (self::PUBLIC_ID_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $index = $tableName.'_public_id_index';

            if (Schema::hasIndex($tableName, $index)) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }

            if (Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('public_id');
                });
            }
        }
    }
};
