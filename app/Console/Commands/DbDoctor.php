<?php

namespace App\Console\Commands;

use App\Support\DbHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pemeriksaan kesehatan database SQLite/libSQL yang read-only.
 *
 * Command ini tidak menjalankan migrasi, VACUUM, checkpoint, atau operasi
 * destruktif lain. Exit code 0 hanya bila seluruh pemeriksaan wajib lulus.
 */
class DbDoctor extends Command
{
    protected $signature = 'db:doctor
        {--connection= : Nama koneksi database (default: koneksi default)}';

    protected $description = 'Periksa kesehatan SQLite/libSQL: FK, journal, busy timeout, synchronous, integrity, dan WAL';

    public function handle(): int
    {
        $name = trim((string) $this->option('connection'));
        $name = $name === '' ? (string) config('database.default') : $name;

        $this->line('MinePOS database doctor (read-only)');
        $this->line('koneksi: '.$name);

        try {
            $connection = DB::connection($name);
            $report = (new DbHealth($connection))->inspect();
        } catch (Throwable $exception) {
            $this->line('  [GAGAL] koneksi: '.$exception->getMessage());
            $this->line('        aksi: periksa DB_CONNECTION, DB_DATABASE, dan pastikan file SQLite ada serta dapat dibaca. Untuk Turso periksa TURSO_DATABASE_URL/TURSO_AUTH_TOKEN.');
            $this->line('Hasil: TIDAK SEHAT (koneksi gagal)');

            return self::FAILURE;
        }

        $this->line('driver: '.$report['driver']);
        $this->line('database: '.$report['database']);
        $this->line('');

        foreach ($report['checks'] as $check) {
            $label = match ($check['status']) {
                'ok' => 'OK',
                'skip' => 'LEWATI',
                default => 'GAGAL',
            };

            $this->line(sprintf('  [%s] %s: %s', $label, $check['name'], $check['message']));

            if ($check['action'] !== null) {
                $this->line('        aksi: '.$check['action']);
            }
        }

        $failed = count(array_filter(
            $report['checks'],
            static fn (array $check): bool => $check['status'] === 'fail',
        ));

        $this->line('');

        if ($report['healthy']) {
            $this->line('Hasil: SEHAT');

            return self::SUCCESS;
        }

        $this->line('Hasil: TIDAK SEHAT ('.$failed.' pemeriksaan gagal)');
        $this->line('Perbaiki aksi di atas sebelum menjalankan migrasi atau menerima trafik tulis.');

        return self::FAILURE;
    }
}
