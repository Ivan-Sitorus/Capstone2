<?php

namespace App\Exports;

use InvalidArgumentException;

/**
 * Batas ekspor berlembar yang dibaca dari config/limits.php.
 *
 * Nilai divalidasi sekali di awal export agar kesalahan konfigurasi gagal
 * cepat dengan pesan jelas, bukan menghasilkan berkas yang salah batas.
 */
final readonly class ExportLimits
{
    public function __construct(
        public int $maxRowsPerSheet,
        public int $maxSheets,
        public int $maxFileRows,
        public int $maxDays,
        public int $chunkSize,
        public int $jobTimeout,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            self::positive('limits.export_max_rows_per_sheet', 100_000),
            self::positive('limits.export_max_sheets', 30),
            self::positive('limits.export_max_file_rows', 1_000_000),
            self::positive('limits.export_max_days', 366),
            self::positive('limits.export_chunk_size', 1_000),
            self::positive('limits.export_job_timeout', 1_800),
        );
    }

    private static function positive(string $key, int $default): int
    {
        $value = (int) config($key, $default);

        if ($value < 1) {
            throw new InvalidArgumentException(
                "Batas ekspor [{$key}] harus minimal 1; nilai terbaca {$value}.",
            );
        }

        return $value;
    }
}
