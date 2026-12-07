<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Kontrak `public_id`: ULID 26 karakter untuk identitas publik 14 tabel.
 *
 * Nilai dibuat di application layer saat model `creating`; kolom database
 * tetap nullable agar P2-04 tidak perlu rebuild tabel. Backfill command
 * mengisi baris lama, lalu unique index P2-11 dipasang setelahnya.
 */
final class PublicId
{
    /** Panjang ULID kanonik (Crockford Base32). */
    public const LENGTH = 26;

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
     * ULID baru yang bisa langsung dipakai sebagai route key.
     */
    public static function generate(): string
    {
        return (string) Str::ulid();
    }

    /**
     * Apakah nilai yang diberikan berbentuk ULID 26 karakter.
     */
    public static function isValid(?string $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
