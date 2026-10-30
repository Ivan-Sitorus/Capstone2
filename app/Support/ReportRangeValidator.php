<?php

namespace App\Support;

use App\Exceptions\QueryTooLargeException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Memvalidasi rentang tanggal laporan tanpa menyentuh state Livewire.
 *
 * Hasilnya berupa peta field (`start`/`end`) ke pesan agar halaman dapat
 * menempelkan error inline pada DatePicker yang tepat.
 */
final class ReportRangeValidator
{
    /**
     * @return array<string, string>
     */
    public function errors(mixed $start, mixed $end, int $maxDays): array
    {
        $errors = [];
        $startDate = self::parse($start);
        $endDate = self::parse($end);

        if (blank($start)) {
            $errors['start'] = 'Tanggal mulai wajib diisi.';
        } elseif ($startDate === null) {
            $errors['start'] = 'Tanggal mulai tidak valid.';
        }

        if (blank($end)) {
            $errors['end'] = 'Tanggal akhir wajib diisi.';
        } elseif ($endDate === null) {
            $errors['end'] = 'Tanggal akhir tidak valid.';
        }

        if ($errors !== []) {
            return $errors;
        }

        if ($endDate->isBefore($startDate)) {
            $errors['end'] = 'Tanggal akhir harus sama atau setelah tanggal mulai.';

            return $errors;
        }

        // Batas rentang dibaca dari config/limits.php agar profil deployment
        // bisa menurunkannya tanpa mengubah kode.
        try {
            QueryGuard::assertDateRange(
                $startDate->toDateString(),
                $endDate->toDateString(),
                $maxDays,
            );
        } catch (QueryTooLargeException $e) {
            $errors['end'] = $e->getMessage();
        }

        return $errors;
    }

    public static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! Carbon::hasFormat($value, 'Y-m-d')) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        return $date->format('Y-m-d') === $value ? $date : null;
    }
}
