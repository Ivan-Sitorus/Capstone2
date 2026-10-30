<?php

return [
    'url' => env('DATAMINING_URL', 'http://datamining:8001'),

    // Batas waktu HTTP/job. Pipeline Prophet bisa puluhan detik sampai
    // beberapa menit pada dataset besar; 1 detik (nilai lama) memutus proses.
    'timeout' => (int) env('DATAMINING_TIMEOUT', 900),

    // Cache payload penuh agar run dengan fingerprint data yang sama cepat.
    'cache_ttl' => (int) env('DATAMINING_CACHE_TTL', 3600),

    // Satu queue khusus agar worker data mining bisa dibatasi 1 proses.
    'queue' => env('DATAMINING_QUEUE', 'datamining'),

    // Dinaikkan saat rumus/pipeline berubah agar cache lama tidak dipakai.
    'code_version' => env('DATAMINING_CODE_VERSION', '3a'),

    // Shared secret untuk POST /run pada service Python. Harus sama dengan
    // DATAMINING_API_KEY di container datamining; kosong berarti service Python
    // menolak semua run (fail-closed).
    'api_key' => env('DATAMINING_API_KEY', ''),
];
