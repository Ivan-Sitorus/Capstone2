<?php

/*
 | Konfigurasi service data mining.
 |
 | Timeout, tries, backoff, dan TTL cache dibaca per profil deployment. Job
 | RunDataMiningJob memakai nilai profil aktif; Vercel dibatasi 780 detik
 | agar tetap di bawah maxDuration Daemon (800 detik) dan memberi ruang
 | untuk boot, HTTP, serta penulisan status. Android tidak menjalankan job
 | sama sekali (capability `datamining_run` dan `queue` false). Cache payload
 | hanya diandalkan pada profil dengan cache persisten; Vercel/Android TTL 0.
 |
 | Payload data mining adalah data-only v2 (`summary`/`tables`/`charts`
 | spec). Tidak ada file chart/gambar yang ditulis oleh job atau service.
 */

$queue = (string) env('DATAMINING_QUEUE', 'datamining');

$intEnv = static function (string $key, int $default): int {
    $value = env($key);

    if ($value === null || $value === '') {
        return $default;
    }

    return (int) $value;
};

$profiles = [
    'vps' => [
        'job_enabled' => true,
        'queue' => $queue,
        // Pipeline Prophet bisa puluhan detik sampai beberapa menit pada
        // dataset besar; 1 detik (nilai lama) memutus proses.
        'timeout' => max(1, $intEnv('DATAMINING_TIMEOUT', 900)),
        'tries' => max(1, $intEnv('DATAMINING_TRIES', 1)),
        'backoff' => max(0, $intEnv('DATAMINING_BACKOFF', 60)),
        // Cache payload penuh hanya berguna pada cache persisten (database).
        'cache_ttl' => max(0, $intEnv('DATAMINING_CACHE_TTL', 3600)),
    ],

    'vercel' => [
        'job_enabled' => true,
        'queue' => $queue,
        // Hard cap Vercel: Daemon/function maxDuration 800 detik. Nilai
        // DATAMINING_TIMEOUT yang lebih besar tetap dipotong ke 780 detik;
        // RunDataMiningJob juga menegakkan cap ini sebagai lapisan kedua.
        'timeout' => min(780, max(1, $intEnv('DATAMINING_TIMEOUT', 780))),
        'tries' => max(1, $intEnv('DATAMINING_TRIES', 1)),
        'backoff' => max(0, $intEnv('DATAMINING_BACKOFF', 60)),
        // CACHE_STORE array Vercel hidup per request/instance dan hilang saat
        // cold start; payload mining tidak boleh diandalkan dari cache ini.
        'cache_ttl' => 0,
    ],

    'android' => [
        'job_enabled' => false,
        'queue' => $queue,
        'timeout' => 0,
        'tries' => 0,
        'backoff' => 0,
        // Android tidak menjalankan job data mining.
        'cache_ttl' => 0,
    ],
];

$activeProfile = env('APP_PROFILE');

if (! is_string($activeProfile) || ! array_key_exists($activeProfile, $profiles)) {
    // config/profiles.php sudah menangani APP_PROFILE untuk local/testing
    // dan menggagalkan boot di production; file ini hanya butuh nilai aman
    // agar tidak error saat config di-cache sebelum validasi profil.
    $activeProfile = 'vps';
}

$active = $profiles[$activeProfile];

return [
    'url' => env('DATAMINING_URL', 'http://datamining:8001'),

    // Nilai efektif profil aktif. DataMiningRunner/MiningClient membaca
    // `timeout` untuk batas HTTP pipeline (profil Vercel tetap dibatasi 60
    // detik oleh client karena request sinkron), sedangkan job memakai nilai
    // profil secara eksplisit.
    'timeout' => (int) $active['timeout'],
    'tries' => (int) $active['tries'],
    'backoff' => (int) $active['backoff'],

    // TTL efektif profil aktif; VPS memakai cache database, Vercel/Android 0.
    'cache_ttl' => (int) $active['cache_ttl'],

    // Satu queue khusus agar worker data mining bisa dibatasi 1 proses.
    'queue' => $queue,

    // Batas umur lock ShouldBeUnique. Job yang tertinggal di queue lebih
    // lama dari ini tetap dicek ulang status run-nya saat dieksekusi.
    'unique_for' => max(60, $intEnv('DATAMINING_UNIQUE_FOR', 3600)),

    // Dinaikkan saat rumus/pipeline berubah agar cache lama tidak dipakai.
    'code_version' => env('DATAMINING_CODE_VERSION', '3a'),

    // Shared secret untuk POST /run pada service Python. Harus sama dengan
    // DATAMINING_API_KEY di container datamining; kosong berarti service Python
    // menolak semua run (fail-closed).
    'api_key' => env('DATAMINING_API_KEY', ''),

    // Matriks timeout/tries/backoff/cache_ttl per profil. Job memilih baris
    // sesuai config('profiles.active'); Android sengaja tidak punya job.
    'profiles' => $profiles,
];
