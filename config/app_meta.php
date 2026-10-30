<?php

return [
    /*
     | Read-only application metadata shown on the About page. The cafe
     | description itself lives in app_settings (`about_description`) and is
     | the only field cafe staff can edit.
     */
    'name' => env('APP_PRODUCT_NAME', 'MinePOS'),
    'version' => env('APP_VERSION', '1.0.0'),
    'developer' => env('APP_DEVELOPER', 'MinePOS Team'),
    'contact_email' => env('APP_CONTACT_EMAIL', ''),
    'contact_phone' => env('APP_CONTACT_PHONE', ''),
    'website' => env('APP_CONTACT_WEBSITE', ''),
    'default_description' => env(
        'APP_ABOUT_DESCRIPTION',
        'MinePOS adalah sistem kasir untuk cafe: mencatat pesanan, mengelola menu dan stok, serta menyajikan laporan penjualan.',
    ),
];
