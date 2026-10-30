<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Fragmen SQL portabel untuk tiga database yang didukung.
 *
 * Semua perbedaan driver berada di sini agar kode aplikasi tidak pernah bercabang
 * langsung pada DB::connection()->getDriverName(). Setiap helper menerima nama
 * driver opsional, sehingga pembuatan SQL dapat diuji unit tanpa membuka
 * koneksi database.
 */
final class DbDialect
{
    public static function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    public static function date(string $expr, ?string $driver = null): string
    {
        if (self::isPostgres(self::resolve($driver))) {
            return "({$expr})::date";
        }

        if (self::isMysql(self::resolve($driver)) || self::isSqlite(self::resolve($driver))) {
            return "DATE({$expr})";
        }

        return "CAST({$expr} AS DATE)";
    }

    /**
     * Format ekspresi tanggal. Argumen $format memakai token portabel
     * (YYYY, MM, DD, HH24, MI, SS, MON, MONTH) dan diterjemahkan per driver.
     */
    public static function dateFormat(string $expr, string $format = 'YYYY-MM-DD', ?string $driver = null): string
    {
        $resolved = self::resolve($driver);
        $escaped = str_replace("'", "''", $format);

        if (self::isPostgres($resolved)) {
            return "to_char({$expr}, '{$escaped}')";
        }

        if (self::isSqlite($resolved)) {
            $native = str_replace("'", "''", self::portableDateFormat($format, true));

            return "strftime('{$native}', {$expr})";
        }

        $native = str_replace("'", "''", self::portableDateFormat($format, false));

        return "DATE_FORMAT({$expr}, '{$native}')";
    }

    public static function likeInsensitive(string $column): string
    {
        return "LOWER({$column}) LIKE LOWER(?)";
    }

    public static function jsonCast(string $placeholder, ?string $driver = null): string
    {
        $resolved = self::resolve($driver);

        if (self::isPostgres($resolved)) {
            return "{$placeholder}::json";
        }

        if (self::isMysql($resolved)) {
            return "CAST({$placeholder} AS JSON)";
        }

        return $placeholder;
    }

    /**
     * Cast integer untuk kolom teks terhitung (mis. sufiks kode pesanan).
     * MySQL menolak "AS INTEGER"; MySQL membutuhkan SIGNED/UNSIGNED.
     */
    public static function integerCast(string $expr, ?string $driver = null): string
    {
        if (self::isMysql(self::resolve($driver))) {
            return "CAST({$expr} AS SIGNED)";
        }

        return "CAST({$expr} AS INTEGER)";
    }

    public static function disableForeignKeys(?string $driver = null): void
    {
        $resolved = self::resolve($driver);

        if (self::isPostgres($resolved)) {
            DB::statement('SET session_replication_role = replica');

            return;
        }

        if (self::isSqlite($resolved)) {
            DB::statement('PRAGMA foreign_keys = OFF');

            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    }

    public static function enableForeignKeys(?string $driver = null): void
    {
        $resolved = self::resolve($driver);

        if (self::isPostgres($resolved)) {
            DB::statement('SET session_replication_role = origin');

            return;
        }

        if (self::isSqlite($resolved)) {
            DB::statement('PRAGMA foreign_keys = ON');

            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    public static function isPostgres(string $driver): bool
    {
        return in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
    }

    public static function isMysql(string $driver): bool
    {
        return in_array($driver, ['mysql', 'mariadb', 'tidb'], true);
    }

    public static function isSqlite(string $driver): bool
    {
        return $driver === 'sqlite';
    }

    private static function resolve(?string $driver): string
    {
        return strtolower($driver ?? self::driver());
    }

    /**
     * Terjemahkan token tanggal portabel ke token native MySQL/SQLite.
     * Urutan token penting: HH24 sebelum HH, MONTH sebelum MON.
     */
    private static function portableDateFormat(string $format, bool $sqlite): string
    {
        $tokens = [
            'YYYY' => '%Y',
            'YY' => '%y',
            'HH24' => '%H',
            'HH' => '%H',
            'MI' => $sqlite ? '%M' : '%i',
            'SS' => '%S',
            'MM' => '%m',
            'DD' => '%d',
            'MONTH' => '%M',
            'MON' => '%b',
        ];

        return preg_replace_callback(
            '/YYYY|YY|HH24|HH|MI|SS|MM|DD|MONTH|MON/',
            static fn (array $match): string => $tokens[strtoupper($match[0])] ?? $match[0],
            $format,
        );
    }
}
