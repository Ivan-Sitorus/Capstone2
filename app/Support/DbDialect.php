<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Fragmen SQL portabel untuk keluarga SQLite.
 *
 * Driver yang didukung hanya sqlite, libsql, dan turso. Ketiganya memakai
 * semantik SQLite yang sama; driver lain ditolak agar tidak ada fallback SQL
 * MySQL/PostgreSQL yang diam-diam dipakai. Setiap helper menerima nama driver
 * opsional sehingga SQL dapat diuji unit tanpa membuka koneksi database.
 */
final class DbDialect
{
    /** @var list<string> */
    private const SQLITE_DRIVERS = ['sqlite', 'libsql', 'turso'];

    public static function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    public static function date(string $expr, ?string $driver = null): string
    {
        self::assertSupported($driver);

        return "DATE({$expr})";
    }

    /**
     * Format ekspresi tanggal memakai token portabel
     * (YYYY, YY, MM, DD, HH24, HH, MI, SS).
     *
     * strftime() SQLite tidak menyediakan nama bulan (MON/MONTH), sehingga
     * token tersebut ditolak dan harus diformat di sisi aplikasi (PHP).
     *
     * @throws InvalidArgumentException ketika token nama bulan diminta
     */
    public static function dateFormat(string $expr, string $format = 'YYYY-MM-DD', ?string $driver = null): string
    {
        self::assertSupported($driver);

        if (str_contains($format, 'MON')) {
            throw new InvalidArgumentException(
                'Token [MON]/[MONTH] tidak didukung di SQLite/libSQL; format nama bulan di aplikasi.',
            );
        }

        $native = str_replace("'", "''", self::sqliteDateFormat($format));

        return "strftime('{$native}', {$expr})";
    }

    public static function likeInsensitive(string $column): string
    {
        return "LOWER({$column}) LIKE LOWER(?)";
    }

    /**
     * SQLite menyimpan JSON sebagai TEXT; tidak ada cast JSON SQL yang perlu
     * ditambahkan. Validasi/encode tetap dilakukan oleh cast model aplikasi.
     */
    public static function jsonCast(string $placeholder, ?string $driver = null): string
    {
        self::assertSupported($driver);

        return $placeholder;
    }

    public static function integerCast(string $expr, ?string $driver = null): string
    {
        self::assertSupported($driver);

        return "CAST({$expr} AS INTEGER)";
    }

    public static function disableForeignKeys(?string $driver = null): void
    {
        self::assertSupported($driver);

        DB::statement('PRAGMA foreign_keys = OFF');
    }

    public static function enableForeignKeys(?string $driver = null): void
    {
        self::assertSupported($driver);

        DB::statement('PRAGMA foreign_keys = ON');
    }

    public static function isSqlite(string $driver): bool
    {
        return in_array(strtolower(trim($driver)), self::SQLITE_DRIVERS, true);
    }

    /**
     * @throws RuntimeException ketika driver tidak termasuk keluarga SQLite
     */
    private static function assertSupported(?string $driver): string
    {
        $resolved = self::resolve($driver);

        if (! in_array($resolved, self::SQLITE_DRIVERS, true)) {
            throw new RuntimeException(
                "Driver database [{$resolved}] tidak didukung. DbDialect hanya mendukung: sqlite, libsql, turso.",
            );
        }

        return $resolved;
    }

    private static function resolve(?string $driver): string
    {
        return strtolower(trim($driver ?? self::driver()));
    }

    /**
     * Terjemahkan token tanggal portabel ke spesifier strftime() SQLite.
     *
     * Urutan token penting: HH24 sebelum HH, YYYY sebelum YY. Token menit
     * memakai %M; token bulan numerik memakai %m. Nama bulan tidak didukung
     * oleh strftime() dan ditolak di dateFormat().
     */
    private static function sqliteDateFormat(string $format): string
    {
        $tokens = [
            'YYYY' => '%Y',
            'YY' => '%y',
            'HH24' => '%H',
            'HH' => '%H',
            'MI' => '%M',
            'SS' => '%S',
            'MM' => '%m',
            'DD' => '%d',
        ];

        return preg_replace_callback(
            '/YYYY|YY|HH24|HH|MI|SS|MM|DD/',
            static fn (array $match): string => $tokens[$match[0]] ?? $match[0],
            $format,
        );
    }
}
