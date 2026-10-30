<?php

namespace App\Support;

use App\Exceptions\QueryTooLargeException;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Penjaga batas query (config/limits.php).
 *
 * Rentang tanggal dihitung inklusif: 1 Januari sampai 30 Januari = 30 hari.
 * Batas baris dan durasi juga inklusif, sehingga nilai tepat sama dengan
 * batas tetap lolos.
 *
 * Contoh:
 *   QueryGuard::assertDateRange($from, $to, config('limits.report_max_days'));
 *   QueryGuard::assertRowCount($rows, config('limits.interactive_max_rows'));
 *   QueryGuard::assertDuration($seconds, config('limits.max_query_seconds'));
 */
final class QueryGuard
{
    public static function assertDateRange(?string $from, ?string $to, int $maxDays): void
    {
        if (self::isBlank($from) || self::isBlank($to)) {
            return;
        }

        if ($maxDays < 1) {
            throw new InvalidArgumentException('Batas rentang tanggal (maxDays) harus minimal 1 hari.');
        }

        try {
            $start = CarbonImmutable::parse($from)->startOfDay();
            $end = CarbonImmutable::parse($to)->startOfDay();
        } catch (Throwable $e) {
            throw new QueryTooLargeException(
                'Format tanggal tidak valid. Gunakan format YYYY-MM-DD.',
                422,
                $e,
            );
        }

        if ($start->greaterThan($end)) {
            throw new QueryTooLargeException(
                'Rentang tanggal tidak valid: tanggal awal melewati tanggal akhir.',
            );
        }

        $days = (int) $start->diffInDays($end) + 1;

        if ($days > $maxDays) {
            throw new QueryTooLargeException(
                "Rentang tanggal maksimal {$maxDays} hari. Permintaan ini mencakup {$days} hari; perkecil rentang tanggal.",
            );
        }
    }

    public static function assertRowCount(int $rows, int $max): void
    {
        if ($max < 1) {
            throw new InvalidArgumentException('Batas jumlah baris (max) harus minimal 1.');
        }

        if ($rows > $max) {
            throw new QueryTooLargeException(
                "Jumlah baris {$rows} melebihi batas {$max}. Persempit filter atau gunakan ekspor bertahap.",
            );
        }
    }

    public static function assertDuration(float $seconds, float $max): void
    {
        if ($max <= 0) {
            throw new InvalidArgumentException('Batas durasi (max) harus lebih dari 0 detik.');
        }

        if ($seconds > $max) {
            throw new QueryTooLargeException(
                'Query berjalan terlalu lama ('.number_format($seconds, 2, ',', '.').' detik; batas '
                .number_format($max, 2, ',', '.').' detik). Persempit rentang atau jalankan lewat queue.',
                409,
            );
        }
    }

    private static function isBlank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
