<?php

namespace App\Console\Commands;

use App\Support\PublicId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verifikasi read-only bahwa seluruh baris pada 14 tabel sudah memiliki
 * `public_id` UUID yang valid. Exit code 0 hanya bila total NULL = 0, total
 * nilai bukan UUID = 0, dan semua tabel/kolom tersedia. Command ini tidak
 * pernah menulis data.
 */
class VerifyPublicIds extends Command
{
    protected $signature = 'public_ids:verify';

    protected $description = 'Verifikasi read-only bahwa semua public_id pada 14 tabel terisi dan berupa UUID valid';

    public function handle(): int
    {
        $rows = [];
        $nullTotal = 0;
        $invalidTotal = 0;
        $missing = [];

        foreach (PublicId::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, PublicId::COLUMN)) {
                $missing[] = $table;
                $rows[] = [$table, 'missing', 'missing', 'missing', 'FAIL'];

                continue;
            }

            $total = DB::table($table)->count();
            $null = DB::table($table)->whereNull(PublicId::COLUMN)->count();
            $invalid = DB::table($table)
                ->whereNotNull(PublicId::COLUMN)
                ->pluck(PublicId::COLUMN)
                ->reject(static fn (mixed $value): bool => PublicId::isValid(is_string($value) ? $value : null))
                ->count();
            $nullTotal += $null;
            $invalidTotal += $invalid;

            $rows[] = [
                $table,
                $total,
                $null,
                $invalid,
                $null === 0 && $invalid === 0 ? 'OK' : 'FAIL',
            ];
        }

        $this->table(['Table', 'Rows', 'NULL public_id', 'Invalid UUID', 'Status'], $rows);

        if ($missing !== []) {
            $this->error(
                'public_ids:verify gagal: tabel/kolom public_id tidak ditemukan untuk '
                .implode(', ', $missing).'. Jalankan migration P2-04 terlebih dahulu.'
            );

            return self::FAILURE;
        }

        if ($nullTotal > 0) {
            $this->error(sprintf(
                'public_ids:verify gagal: %d baris masih memiliki public_id NULL. '
                .'Jalankan `php artisan public_ids:backfill`, lalu ulangi verifikasi.',
                $nullTotal,
            ));

            return self::FAILURE;
        }

        if ($invalidTotal > 0) {
            $this->error(sprintf(
                'public_ids:verify gagal: %d baris memiliki public_id yang bukan UUID valid. '
                .'Perbaiki nilai tersebut lalu ulangi verifikasi.',
                $invalidTotal,
            ));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'public_ids:verify OK: 0 NULL public_id across %d tables.',
            count(PublicId::TABLES),
        ));

        return self::SUCCESS;
    }
}
