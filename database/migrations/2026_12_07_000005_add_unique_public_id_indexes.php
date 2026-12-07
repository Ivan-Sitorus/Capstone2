<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P2-11 Release C: unique index `public_id` pada 14 tabel bisnis.
 *
 * Migration ini sengaja dipisah dari P2-04 dan hanya boleh dijalankan setelah
 * command `public_ids:backfill`. Guard membaca NULL count lebih dulu; bila ada
 * baris NULL, migration abort dengan pesan actionable dan tidak tercatat di
 * tabel `migrations`. Tidak ada data yang ditulis, dinormalisasi, atau dihapus.
 *
 * Semua operasi idempoten: re-run setelah partial failure hanya membuat index
 * yang belum ada, dan `down()` hanya menghapus unique index (kolom serta index
 * non-unik P2-04 tetap ada).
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
        $this->assertSchemaAndDataReady();

        foreach (self::PUBLIC_ID_TABLES as $tableName) {
            $index = $tableName.'_public_id_unique';

            if (Schema::hasIndex($tableName, $index, 'unique')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($index): void {
                $table->unique('public_id', $index);
            });
        }
    }

    public function down(): void
    {
        foreach (self::PUBLIC_ID_TABLES as $tableName) {
            $index = $tableName.'_public_id_unique';

            if (! Schema::hasTable($tableName) || ! Schema::hasIndex($tableName, $index, 'unique')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($index): void {
                $table->dropUnique($index);
            });
        }
    }

    /**
     * Baca-only precheck: kolom P2-04 harus ada dan tidak boleh ada NULL.
     * Dijalankan sebelum DDL apa pun sehingga kegagalan tidak meninggalkan
     * migration tercatat atau unique index parsial.
     */
    private function assertSchemaAndDataReady(): void
    {
        $missing = [];
        $nullTables = [];

        foreach (self::PUBLIC_ID_TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'public_id')) {
                $missing[] = $tableName;

                continue;
            }

            $nullCount = DB::table($tableName)->whereNull('public_id')->count();

            if ($nullCount > 0) {
                $nullTables[] = $tableName.'='.$nullCount;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Cannot add unique public_id indexes: table/column public_id is missing for '
                .implode(', ', $missing).'. Apply the P2-04 additive migration first, then rerun '
                .'`php artisan migrate --force`.'
            );
        }

        if ($nullTables !== []) {
            throw new RuntimeException(
                'Cannot add unique public_id indexes: NULL public_id rows found ('
                .implode(', ', $nullTables).'). Run `php artisan public_ids:backfill` on the target '
                .'database, confirm `php artisan public_ids:verify` exits 0, then rerun '
                .'`php artisan migrate --force`. This migration writes no data and was not recorded.'
            );
        }
    }
};
