<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled retention and verification tasks (P3-12)
|--------------------------------------------------------------------------
|
| Satu scheduler saja: jangan menjalankan `schedule:work` dan cron
| `schedule:run` bersamaan. Semua jadwal memakai zona waktu bisnis yang sama
| (Asia/Jakarta, UTC+7 tanpa DST) dan `withoutOverlapping` agar satu command
| tidak pernah berjalan ganda bila eksekusi sebelumnya belum selesai.
|
| Waktu harian sengaja dijeda agar command pemangkas tidak berebut penulis
| SQLite/libSQL pada menit yang sama:
| - 01:00 exports:cleanup
| - 01:30 datamining:prune
| - 02:00 ops:prune
| - 02:30 qris:prune
| - 03:00 backup:verify
|
| `stock:release-expired-reservations` berjalan tiap menit dengan masa kunci
| 5 menit. Masa kunci harian dibatasi di bawah 24 jam agar kunci yang macet
| tidak memblokir jadwal hari berikutnya.
|
*/

$scheduleTimezone = 'Asia/Jakarta';

Schedule::command('exports:cleanup')
    ->name('cleanup-expired-exports')
    ->dailyAt('01:00')
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(60);

Schedule::command('stock:release-expired-reservations')
    ->name('release-expired-stock-reservations')
    ->everyMinute()
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(5);

Schedule::command('datamining:prune')
    ->name('prune-datamining-runs')
    ->dailyAt('01:30')
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(120);

Schedule::command('ops:prune')
    ->name('prune-operational-data')
    ->dailyAt('02:00')
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(120);

Schedule::command('qris:prune')
    ->name('prune-qris-proofs')
    ->dailyAt('02:30')
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(120);

Schedule::command('backup:verify')
    ->name('verify-database-backup')
    ->dailyAt('03:00')
    ->timezone($scheduleTimezone)
    ->withoutOverlapping(180);
