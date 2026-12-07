<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Satukan kode batch ke format kanonik BAT-DDMMYY-NNN.
 *
 * Baris lama memakai prefiks BCH- dan sufiks tanpa padding (mis. BCH-280626-7),
 * sedangkan kode kanonik memakai BAT- dengan sufiks 3 digit. Migrasi ini:
 *  - mengganti prefiks BCH- menjadi BAT-,
 *  - mem-padding sufiks numerik menjadi 3 digit tanpa mengubah nomor bila masih bebas,
 *  - memberi sufiks baru bila hasil normalisasi bentrok dengan kode yang sudah ada,
 *  - idempoten: baris kanonik tidak disentuh sehingga aman dijalankan ulang.
 *
 * Semua operasi memakai query builder portabel (tanpa SQL khusus driver) agar
 * berjalan sama di SQLite maupun PostgreSQL.
 */
return new class extends Migration
{
    /** Format kanonik yang menjadi tujuan normalisasi. */
    private const CANONICAL_PATTERN = '/^BAT-(\d{6})-(\d{3})$/';

    /** Kode lama/varian yang masih dapat diparse menjadi tanggal dan sufiks. */
    private const PARSEABLE_PATTERN = '/^(?:BCH|BAT)-(\d{6})-(\d+)$/';

    public function up(): void
    {
        $used = $this->canonicalSuffixes();

        DB::table('ingredient_batches')
            ->whereNotNull('batch_code')
            ->select('id', 'batch_code', 'received_at', 'created_at')
            ->chunkById(500, function ($rows) use (&$used): void {
                foreach ($rows as $row) {
                    $code = (string) $row->batch_code;

                    if (preg_match(self::CANONICAL_PATTERN, $code) === 1) {
                        continue;
                    }

                    if (! str_starts_with($code, 'BCH-') && ! str_starts_with($code, 'BAT-')) {
                        continue;
                    }

                    $normalized = $this->normalize($code, $row, $used);

                    if ($normalized === $code) {
                        continue;
                    }

                    DB::table('ingredient_batches')
                        ->where('id', $row->id)
                        ->update(['batch_code' => $normalized]);
                }
            });
    }

    public function down(): void
    {
        DB::table('ingredient_batches')
            ->whereNotNull('batch_code')
            ->select('id', 'batch_code')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $code = (string) $row->batch_code;

                    if (! str_starts_with($code, 'BAT-')) {
                        continue;
                    }

                    DB::table('ingredient_batches')
                        ->where('id', $row->id)
                        ->update(['batch_code' => 'BCH-'.substr($code, 4)]);
                }
            });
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
};
