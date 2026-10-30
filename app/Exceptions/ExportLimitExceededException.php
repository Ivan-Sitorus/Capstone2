<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Dilempar saat berkas ekspor melewati batas yang diizinkan
 * (config/limits.php: export_max_*).
 *
 * Ekspor berjalan di queue, jadi pesan exception ini disimpan pada kolom
 * `error` catatan report_exports agar admin melihat alasan penolakan yang
 * jelas tanpa membuka log worker.
 */
final class ExportLimitExceededException extends RuntimeException
{
    public static function fileRows(int $maxRows): self
    {
        return new self(
            "Jumlah baris ekspor melebihi batas maksimal {$maxRows} baris per berkas. "
            .'Persempit rentang tanggal lalu ekspor bertahap.',
        );
    }

    public static function sheetCount(int $maxSheets): self
    {
        return new self(
            "Ekspor membutuhkan lebih dari {$maxSheets} worksheet. "
            .'Persempit rentang tanggal agar jumlah lembar bulanan berkurang.',
        );
    }
}
