<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normalisasi kode batch lama ke format kanonik BAT-DDMMYY-NNN.
 *
 * Pengganti data migration `2026_10_30_000001_normalize_ingredient_batch_codes`
 * yang diarsipkan ke `database/migrations-archive/`. Hanya menyentuh baris yang
 * sudah ada; tidak membuat data seed. Idempoten dan mendukung `--dry-run`.
 */
class NormalizeBatchCodes extends Command
{
    /** Format kanonik yang menjadi tujuan normalisasi. */
    private const CANONICAL_PATTERN = '/^BAT-(\d{6})-(\d{3})$/';

    /** Kode lama/varian yang masih dapat diparse menjadi tanggal dan sufiks. */
    private const PARSEABLE_PATTERN = '/^(?:BCH|BAT)-(\d{6})-(\d+)$/';

    protected $signature = 'minepos:normalize-batch-codes
        {--dry-run : Laporkan perubahan tanpa menulis ke database}';

    protected $description = 'Normalisasi kode batch lama (BCH-/tanpa padding) ke format kanonik BAT-DDMMYY-NNN';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! Schema::hasTable('ingredient_batches')) {
            $this->warn('Tabel ingredient_batches tidak ada; tidak ada yang dinormalisasi.');

            return self::SUCCESS;
        }

        $used = $this->canonicalSuffixes();
        $changed = 0;
        $skipped = 0;

        DB::table('ingredient_batches')
            ->whereNotNull('batch_code')
            ->select('id', 'batch_code', 'received_at', 'created_at')
            ->chunkById(500, function ($rows) use (&$used, &$changed, &$skipped, $dryRun): void {
                foreach ($rows as $row) {
                    $code = (string) $row->batch_code;

                    if (preg_match(self::CANONICAL_PATTERN, $code) === 1) {
                        continue;
                    }

                    if (! str_starts_with($code, 'BCH-') && ! str_starts_with($code, 'BAT-')) {
                        $skipped++;

                        continue;
                    }

                    $normalized = $this->normalize($code, $row, $used);

                    if ($normalized === $code) {
                        continue;
                    }

                    $changed++;

                    if ($dryRun) {
                        continue;
                    }

                    DB::table('ingredient_batches')
                        ->where('id', $row->id)
                        ->update(['batch_code' => $normalized]);
                }
            });

        $this->info(sprintf(
            'Batch codes normalized: %d, skipped: %d, dry-run: %s.',
            $changed,
            $skipped,
            $dryRun ? 'yes' : 'no',
        ));

        return self::SUCCESS;
    }

    /**
     * Sufiks yang sudah dipakai tiap segmen tanggal oleh kode kanonik, dipakai
     * untuk mendeteksi dan menghindari bentrok.
     *
     * @return array<string, array<int, true>>
     */
    private function canonicalSuffixes(): array
    {
        $used = [];

        DB::table('ingredient_batches')
            ->whereNotNull('batch_code')
            ->where('batch_code', 'like', 'BAT-%')
            ->select('id', 'batch_code')
            ->chunkById(500, function ($rows) use (&$used): void {
                foreach ($rows as $row) {
                    if (preg_match(self::CANONICAL_PATTERN, (string) $row->batch_code, $match) === 1) {
                        $used[$match[1]][(int) $match[2]] = true;
                    }
                }
            });

        return $used;
    }

    /**
     * Ubah satu kode non-kanonik menjadi BAT-DDMMYY-NNN yang belum dipakai.
     *
     * Nomor asli dipertahankan bila sudah bebas; hanya bentrok yang diberi
     * nomor berikutnya yang masih tersedia pada tanggal yang sama.
     *
     * @param  object{received_at: ?string, created_at: ?string}  $row
     * @param  array<string, array<int, true>>  $used
     */
    private function normalize(string $code, object $row, array &$used): string
    {
        $date = null;
        $suffix = null;

        if (preg_match(self::PARSEABLE_PATTERN, $code, $match) === 1) {
            $date = $match[1];
            $suffix = (int) $match[2];
        }

        $date ??= $this->dateSegment($row);

        if ($suffix !== null && $suffix > 0 && $suffix <= 999 && ! isset($used[$date][$suffix])) {
            $used[$date][$suffix] = true;

            return 'BAT-'.$date.'-'.str_pad((string) $suffix, 3, '0', STR_PAD_LEFT);
        }

        $suffix = $this->nextFreeSuffix($date, $used);
        $used[$date][$suffix] = true;

        return 'BAT-'.$date.'-'.str_pad((string) $suffix, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Nomor berikutnya yang belum dipakai pada segmen tanggal tersebut.
     *
     * @param  array<string, array<int, true>>  $used
     */
    private function nextFreeSuffix(string $date, array &$used): int
    {
        $suffix = empty($used[$date]) ? 1 : max(array_keys($used[$date])) + 1;

        while (isset($used[$date][$suffix])) {
            $suffix++;
        }

        return $suffix;
    }

    /**
     * Segmen tanggal untuk kode yang tidak memuat tanggal yang dapat diparse.
     *
     * @param  object{received_at: ?string, created_at: ?string}  $row
     */
    private function dateSegment(object $row): string
    {
        foreach (['received_at', 'created_at'] as $column) {
            $value = $row->{$column} ?? null;

            if (blank($value)) {
                continue;
            }

            $timestamp = strtotime((string) $value);

            if ($timestamp !== false) {
                return date('dmy', $timestamp);
            }
        }

        return now()->format('dmy');
    }
}
