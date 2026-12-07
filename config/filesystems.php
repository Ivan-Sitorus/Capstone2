<?php

/*
|--------------------------------------------------------------------------
| S3 / R2 Compatible Cloud Disks
|--------------------------------------------------------------------------
|
| Disk logis `media`, `private`, dan `exports` pada profil `vercel` memakai
| object storage S3-compatible (AWS S3 atau Cloudflare R2). Semua kredensial
| dan alamat bucket berasal dari env; tidak ada nilai rahasia di berkas ini.
|
| Env utama (R2_* menang atas AWS_*):
|
| - R2_ACCESS_KEY_ID / AWS_ACCESS_KEY_ID
| - R2_SECRET_ACCESS_KEY / AWS_SECRET_ACCESS_KEY
| - R2_REGION / AWS_DEFAULT_REGION
|   (R2 memakai `auto`; AWS memakai region bucket, default `us-east-1`)
| - R2_ENDPOINT / AWS_ENDPOINT
|   (R2: https://<account-id>.r2.cloudflarestorage.com, tanpa slash akhir)
| - R2_USE_PATH_STYLE_ENDPOINT / AWS_USE_PATH_STYLE_ENDPOINT
|   (R2 membutuhkan `true`)
| - R2_MEDIA_BUCKET / R2_PRIVATE_BUCKET / R2_EXPORTS_BUCKET
|   (fallback AWS_MEDIA_BUCKET / AWS_PRIVATE_BUCKET / AWS_EXPORTS_BUCKET,
|   lalu AWS_BUCKET)
| - R2_MEDIA_URL (fallback AWS_MEDIA_URL lalu AWS_URL)
| - FILESYSTEM_S3_THROW / FILESYSTEM_S3_REPORT (default true / false)
| - R2_BUCKET / R2_URL (hanya disk `s3` generik; fallback AWS_BUCKET / AWS_URL)
|
| `media` publik dan boleh memakai domain CDN di R2_MEDIA_URL. `private` dan
| `exports` privat: unduh lewat signed URL, bukan URL publik, sehingga kedua
| disk itu sengaja tidak diberi kunci `url`.
|
| CORS (diset pada bucket, bukan di PHP):
| - Hanya perlu bila browser mengunggah langsung dengan presigned PUT/POST.
|   Upload server-side biasa tidak membutuhkan CORS.
| - Allow GET/HEAD dari APP_URL dan domain pelanggan; allow PUT/POST hanya
|   dari origin aplikasi; izinkan header Content-Type dan x-amz-*; expose
|   ETag; max-age 3600 detik.
| - Jangan memakai `*` bersama kredensial/cookie; batasi aturan per bucket.
|
| Lifecycle (diset pada bucket, bukan di PHP):
| - `private`: object boleh kedaluwarsa, misalnya 90 hari, selaras dengan
|   qris:prune. Record pembayaran tetap disimpan di database.
| - `exports`: object boleh kedaluwarsa lebih cepat, misalnya 30 hari,
|   setelah job export dan cleanup selesai.
| - `media`: jangan lifecycle-delete; gambar menu diganti/dihapus aplikasi.
| - Batalkan incomplete multipart upload setelah 1 hari.
|
| Adapter `league/flysystem-aws-s3-v3` sengaja belum diwajibkan di sini.
| P4-08 menambahkannya lewat slot Composer; konfigurasi dan test P4-02 hanya
| memakai disk fake/local sehingga tidak gagal saat adapter belum terpasang.
|
| `throw` cloud diset true agar kegagalan I/O cloud terlihat, bukan menjadi
| `false` diam-diam. Disk lokal mempertahankan `throw = false` seperti
| sebelumnya. `report` cloud false agar exception tidak dilaporkan ganda.
|
*/

$s3Base = [
    'driver' => 's3',
    'key' => env('R2_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID')),
    'secret' => env('R2_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY')),
    'region' => env('R2_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
    'endpoint' => env('R2_ENDPOINT', env('AWS_ENDPOINT')),
    'use_path_style_endpoint' => env('R2_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
    'throw' => env('FILESYSTEM_S3_THROW', true),
    'report' => env('FILESYSTEM_S3_REPORT', false),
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
    | Signed URL TTL
    |--------------------------------------------------------------------------
    |
    | Umur signed URL dalam menit untuk disk logis privat. Plan menetapkan
    | 5-15 menit; default 15 sama dengan StorageUrl::DEFAULT_TTL_MINUTES.
    | Disk `media` publik tidak memakai TTL. Call site yang memanggil
    | StorageUrl::temporary() harus meneruskan nilai ini agar TTL cloud dan
    | lokal konsisten dengan konfigurasi. Nilai harus bilangan bulat positif;
    | konfigurasi tidak melakukan clamp supaya salah isi env terlihat saat
    | test/deploy.
    |
    */

    'signed_url_ttl' => [
        'private' => (int) env('STORAGE_PRIVATE_SIGNED_URL_TTL', 15),
        'exports' => (int) env('STORAGE_EXPORTS_SIGNED_URL_TTL', 15),
    ],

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
    | Disk `media` publik (lokal atau S3/R2 publik/CDN). Disk `private` dan
    | `exports` privat; keduanya hanya boleh diakses lewat signed URL dengan
    | TTL dari `filesystems.signed_url_ttl`. Detail CORS, lifecycle, dan env
    | cloud ada di blok komentar S3/R2 di bagian atas berkas ini.
    |
    | Kode baru tidak memakai disk fisik secara langsung; gunakan tiga nama
    | logis lewat App\Support\StorageUrl.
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

        /*
        | Disk `s3` generik dipertahankan untuk FILESYSTEM_DISK=s3 dan worker
        | lama. Disk ini bukan pemetaan logis; kode baru memakai media-s3,
        | private-s3, atau exports-s3 lewat StorageUrl.
        */
        's3' => array_merge($s3Base, [
            'bucket' => env('R2_BUCKET', env('AWS_BUCKET')),
            'url' => env('R2_URL', env('AWS_URL')),
        ]),

        /*
        | Disk logis `media` untuk Vercel: publik/CDN. `url` menunjuk domain
        | publik bucket atau CDN (R2_MEDIA_URL); berkas di disk ini tidak
        | memakai signed URL.
        */
        'media-s3' => array_merge($s3Base, [
            'bucket' => env('R2_MEDIA_BUCKET', env('AWS_MEDIA_BUCKET', env('AWS_BUCKET'))),
            'url' => env('R2_MEDIA_URL', env('AWS_MEDIA_URL', env('AWS_URL'))),
            'visibility' => 'public',
        ]),

        /*
        | Disk logis `private` untuk Vercel: privat, akses hanya lewat signed
        | URL (TTL `signed_url_ttl.private`). Sengaja tanpa kunci `url` agar
        | tidak ada jalur URL publik yang tidak bertanda tangan.
        */
        'private-s3' => array_merge($s3Base, [
            'bucket' => env('R2_PRIVATE_BUCKET', env('AWS_PRIVATE_BUCKET', env('AWS_BUCKET'))),
            'visibility' => 'private',
        ]),

        /*
        | Disk logis `exports` untuk Vercel: privat, akses hanya lewat signed
        | URL (TTL `signed_url_ttl.exports`). Sengaja tanpa kunci `url` agar
        | unduhan laporan selalu bertanda tangan.
        */
        'exports-s3' => array_merge($s3Base, [
            'bucket' => env('R2_EXPORTS_BUCKET', env('AWS_EXPORTS_BUCKET', env('AWS_BUCKET'))),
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
