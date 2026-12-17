<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Kontrak `public_id`: UUID v4 36 karakter untuk identitas publik 14 tabel.
 *
 * Nilai dibuat di application layer saat model `creating`; kolom database
 * tetap nullable agar P2-04 tidak perlu rebuild tabel. Backfill command
 * mengisi baris lama, lalu unique index P2-11 dipasang setelahnya.
 */
final class PublicId
{
    /** Panjang UUID kanonik (8-4-4-4-12). */
    public const LENGTH = 36;

    /** Nama kolom yang dipakai semua model. */
    public const COLUMN = 'public_id';

    /**
     * 14 tabel bisnis yang wajib memiliki `public_id` unik.
     *
     * @var list<string>
     */
    public const TABLES = [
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

    /**
     * UUID v4 baru yang bisa langsung dipakai sebagai route key.
     */
    public static function generate(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Apakah nilai yang diberikan berbentuk UUID kanonik.
     */
    public static function isValid(?string $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }
}
