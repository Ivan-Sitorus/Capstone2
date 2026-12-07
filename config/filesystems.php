<?php

$s3Base = [
    'driver' => 's3',
    'key' => env('R2_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID')),
    'secret' => env('R2_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY')),
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    'endpoint' => env('R2_ENDPOINT', env('AWS_ENDPOINT')),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'throw' => false,
    'report' => false,
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Export Disk
    |--------------------------------------------------------------------------
    |
    | Nama disk privat untuk berkas XLSX hasil antrean ekspor. Kode aplikasi
    | baru memakai StorageUrl::disk('exports'); kunci ini dipertahankan untuk
    | kompatibilitas worker ekspor yang sudah ada.
    |
    */

    'export_disk' => env('EXPORT_DISK', 'exports'),

    /*
    |--------------------------------------------------------------------------
    | Logical Disks
    |--------------------------------------------------------------------------
    |
    | Kode aplikasi hanya memakai tiga nama logis: media, private, exports.
    | Pemetaan ke disk fisik dipilih per profil deployment, sehingga service
    | tidak perlu membaca APP_PROFILE atau bercabang menurut profil.
    |
    */

    'logical_disks' => [

        'vps' => [
            'media' => 'media',
            'private' => 'private',
            'exports' => 'exports',
        ],

        'vercel' => [
            'media' => 'media-s3',
            'private' => 'private-s3',
            'exports' => 'exports-s3',
        ],

        'android' => [
            'media' => 'media',
            'private' => 'private',
            'exports' => 'exports',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Disk `media` harus publik (lokal atau S3/R2 publik/CDN). Disk `private`
    | dan `exports` harus privat; URL keduanya harus URL bertanda tangan.
    |
    | S3/R2 memakai placeholder env AWS_* atau R2_*; tidak ada kredensial
    | yang ditulis di berkas ini. Untuk Cloudflare R2 isi R2_ENDPOINT dan
    | set AWS_USE_PATH_STYLE_ENDPOINT=true.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'exports' => [
            'driver' => 'local',
            'root' => storage_path('app/exports'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
        | Disk logis `media` untuk VPS/Android. Root sama dengan public agar
        | berkas lama tetap tersedia lewat symlink storage:link.
        */
        'media' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('MEDIA_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/storage'),
            'visibility' => 'public',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        /*
        | Disk logis `private` untuk VPS/Android. URL unik diperlukan agar
        | route berkas bertanda tangan tidak bentrok dengan disk `local`.
        */
        'private' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'url' => env('PRIVATE_STORAGE_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/private-storage'),
            'visibility' => 'private',
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        /*
        | Disk logis `media` untuk Vercel: publik/CDN.
        */
        'media-s3' => array_merge($s3Base, [
            'bucket' => env('R2_MEDIA_BUCKET', env('AWS_MEDIA_BUCKET', env('AWS_BUCKET'))),
            'url' => env('R2_MEDIA_URL', env('AWS_MEDIA_URL', env('AWS_URL'))),
            'visibility' => 'public',
        ]),

        /*
        | Disk logis `private` untuk Vercel: privat, akses lewat signed URL.
        */
        'private-s3' => array_merge($s3Base, [
            'bucket' => env('R2_PRIVATE_BUCKET', env('AWS_PRIVATE_BUCKET', env('AWS_BUCKET'))),
            'url' => env('R2_PRIVATE_URL', env('AWS_PRIVATE_URL', env('AWS_URL'))),
            'visibility' => 'private',
        ]),

        /*
        | Disk logis `exports` untuk Vercel: privat, akses lewat signed URL.
        */
        'exports-s3' => array_merge($s3Base, [
            'bucket' => env('R2_EXPORTS_BUCKET', env('AWS_EXPORTS_BUCKET', env('AWS_BUCKET'))),
            'url' => env('R2_EXPORTS_URL', env('AWS_EXPORTS_URL', env('AWS_URL'))),
            'visibility' => 'private',
        ]),

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
