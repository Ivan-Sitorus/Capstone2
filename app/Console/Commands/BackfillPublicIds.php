<?php

namespace App\Console\Commands;

use App\Support\PublicId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isi `public_id` untuk baris lama pada 14 tabel bisnis.
 *
 * Idempoten: hanya baris dengan `public_id` NULL yang disentuh. Mendukung
 * `--dry-run` tanpa menulis apa pun. Dipakai pada Release B, sebelum
 * migration unique index (Release C) dijalankan.
 */
class BackfillPublicIds extends Command
{
    /** Ukuran batch agar tabel besar tidak dimuat sekaligus. */
    private const CHUNK_SIZE = 500;

    protected $signature = 'public_ids:backfill
        {--dry-run : Laporkan jumlah baris yang akan diisi tanpa menulis ke database}';

    protected $description = 'Isi public_id UUID pada 14 tabel tanpa menimpa nilai yang sudah ada';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rows = [];
        $missing = [];
        $totalFilled = 0;
        $totalWouldFill = 0;
        $totalRemaining = 0;

        foreach (PublicId::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, PublicId::COLUMN)) {
                $missing[] = $table;

                continue;
            }

            $nullBefore = DB::table($table)->whereNull(PublicId::COLUMN)->count();
            $filled = 0;

            if (! $dryRun && $nullBefore > 0) {
                DB::table($table)
                    ->whereNull(PublicId::COLUMN)
                    ->select('id')
                    ->chunkById(self::CHUNK_SIZE, function ($records) use ($table, &$filled): void {
                        foreach ($records as $record) {
                            $updated = DB::table($table)
                                ->where('id', $record->id)
                                ->whereNull(PublicId::COLUMN)
                                ->update([PublicId::COLUMN => PublicId::generate()]);

                            $filled += $updated;
                        }
                    });
            }

            $remaining = $dryRun
                ? $nullBefore
                : DB::table($table)->whereNull(PublicId::COLUMN)->count();

            $rows[] = [
                $table,
                $nullBefore,
                $dryRun ? 0 : $filled,
                $remaining,
            ];

            $totalFilled += $filled;
            $totalWouldFill += $nullBefore;
            $totalRemaining += $remaining;
        }

        $this->table(['Table', 'NULL before', 'Filled', 'Remaining'], $rows);

        if ($missing !== []) {
            $this->error(
                'public_ids:backfill tidak dapat berjalan: tabel/kolom public_id tidak ditemukan untuk '
                .implode(', ', $missing).'. Jalankan migration P2-04 terlebih dahulu.'
            );

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info(sprintf(
                'Dry run: %d public_id(s) would be filled across %d tables; no rows were written.',
                $totalWouldFill,
                count(PublicId::TABLES),
            ));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Backfill complete: %d public_id(s) filled; %d NULL remaining.',
            $totalFilled,
            $totalRemaining,
        ));

        return $totalRemaining === 0 ? self::SUCCESS : self::FAILURE;
    }
}
