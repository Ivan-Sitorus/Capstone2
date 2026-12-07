<?php

use App\Enums\Capability;
use App\Http\Middleware\VerifyCronSecret;
use App\Profiles\ProfileManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
 * Route API non-pelanggan.
 *
 * Endpoint pelanggan `/api/pesanan*` berada di routes/customer-api.php dan
 * hanya dimuat ketika profile mengaktifkan capability `customer_api`; jangan
 * menambah route pelanggan di file ini karena file ini selalu dimuat.
 */

/*
 * Endpoint cron internal untuk Vercel Daemons/Cron (dikonsumsi P6-06).
 *
 * File ini dipasang Laravel di bawah prefix `/api`, sehingga URI finalnya
 * adalah `/api/internal/cron/queue` dan `/api/internal/cron/schedule`.
 *
 * Route hanya didaftarkan bila:
 *  - environment aplikasi `production`; preview Vercel (`VERCEL_ENV=preview`)
 *    tidak boleh menjalankan cron/queue lewat HTTP, dan
 *  - capability profil mengizinkan (`queue` / `scheduler`). Android mematikan
 *    keduanya, jadi route tidak pernah ada di perangkat.
 *
 * Kedua handler adalah perintah satu kali (`--stop-when-empty`,
 * `--max-time=50`, `schedule:run`), bukan daemon, sehingga endpoint tidak
 * pernah meninggalkan proses `schedule:work`/`queue:work` jangka panjang.
 * Pencegahan eksekusi tugas terjadwal yang tumpang tindih tetap menjadi
 * tanggung jawab jadwal P3-12 (`withoutOverlapping`) dan hanya satu
 * scheduler daemon yang boleh aktif (P5-05/P6-06).
 * Vercel Cron mengirim GET dengan `Authorization: Bearer <CRON_SECRET>`,
 * sedangkan pemanggilan manual dapat memakai GET/POST dan `X-Cron-Secret`.
 */
$profiles = app(ProfileManager::class);

$vercelEnvironment = env('VERCEL_ENV');
$isVercelPreview = is_string($vercelEnvironment)
    && $vercelEnvironment !== ''
    && $vercelEnvironment !== 'production';

$internalCronEnabled = app()->environment('production') && ! $isVercelPreview;

if ($internalCronEnabled && $profiles->can(Capability::Queue)) {
    Route::match(['GET', 'POST'], '/internal/cron/queue', function () {
        $exitCode = Artisan::call('queue:work', [
            '--stop-when-empty' => true,
            '--max-time' => 50,
        ]);

        return response()->json([
            'status' => $exitCode === 0 ? 'ok' : 'failed',
            'command' => 'queue:work',
            'exit_code' => $exitCode,
        ], $exitCode === 0 ? 200 : 500, ['Cache-Control' => 'no-store']);
    })->middleware(VerifyCronSecret::class)->name('internal.cron.queue');
}

if ($internalCronEnabled && $profiles->can(Capability::Scheduler)) {
    Route::match(['GET', 'POST'], '/internal/cron/schedule', function () {
        $exitCode = Artisan::call('schedule:run');

        return response()->json([
            'status' => $exitCode === 0 ? 'ok' : 'failed',
            'command' => 'schedule:run',
            'exit_code' => $exitCode,
        ], $exitCode === 0 ? 200 : 500, ['Cache-Control' => 'no-store']);
    })->middleware(VerifyCronSecret::class)->name('internal.cron.schedule');
}
