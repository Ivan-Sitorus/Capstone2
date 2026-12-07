<?php

/*
 | Profil deployment MinePOS (plan §5.3).
 |
 | `active` adalah satu-satunya tempat APP_PROFILE dibaca, dan hanya saat
 | config dimuat. Nilai kosong hanya boleh jatuh ke vps di local/testing;
 | production tetap gagal saat boot lewat ProfileServiceProvider.
 |
 | Capability keys adalah sumber kebenaran matriks fitur. Setiap profil wajib
 | memuat seluruh 13 key dengan boolean eksplisit. Key hilang/unknown atau
 | nilai non-boolean menggagalkan boot.
 |
 | Key harus sama persis dengan case `App\Enums\Capability`; enum adalah
 | antarmuka typed, sedangkan bentuk config tetap string-keyed.
 */

$active = env('APP_PROFILE');
$environment = env('APP_ENV', 'production');

if (($active === null || $active === '') && in_array($environment, ['local', 'testing'], true)) {
    $active = 'vps';
}

return [
    'active' => $active,

    'profiles' => [
        'vps' => [
            'capabilities' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => true,
                'datamining_run' => true,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => true,
                'scheduler' => true,
                'auth' => true,
                'admin_lite' => false,
            ],
        ],

        'vercel' => [
            'capabilities' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => false,
                'datamining_run' => false,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => true,
                'scheduler' => true,
                'auth' => true,
                'admin_lite' => false,
            ],
        ],

        'android' => [
            'capabilities' => [
                'customer_web' => false,
                'customer_api' => false,
                'receipt' => false,
                'qris_proof' => false,
                'image_upload' => false,
                'exports' => false,
                'datamining_run' => false,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => false,
                'scheduler' => false,
                'auth' => false,
                'admin_lite' => false,
            ],
        ],
    ],
];
