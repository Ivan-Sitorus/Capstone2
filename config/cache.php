<?php

use Illuminate\Support\Str;

/*
 | Default cache per profil deployment (plan Appendix A).
 |
 | CACHE_STORE tetap menjadi knob utama: nilai env dipakai apa adanya,
 | kecuali kombinasi yang tidak didukung profil (lihat guard Vercel di
 | bawah). Blok ini hanya memilih default saat env kosong:
 | - vercel : `array` per-request; cache `database` ditolak karena filesystem
 |            container ephemeral dan tidak ada cache database lintas request.
 | - android: `database` lokal supaya cache tetap jalan offline.
 | - vps    : `database`, sama seperti perilaku sebelumnya.
 | - testing: `array` supaya suite tidak menyentuh cache database.
 |
 | Semua pembacaan terjadi saat config dimuat (bukan saat request), tanpa
 | closure, sehingga aman untuk `config:cache`.
 */

$environment = env('APP_ENV', 'production');
$profile = env('APP_PROFILE');
$profileIsExplicit = is_string($profile) && $profile !== '';

if (! $profileIsExplicit && in_array($environment, ['local', 'testing'], true)) {
    $profile = 'vps';
}

$profileDefaults = [
    'vps' => ['store' => 'database'],
    'vercel' => ['store' => 'array'],
    'android' => ['store' => 'database'],
    'testing' => ['store' => 'array'],
];

$defaults = $profileDefaults['vps'];

if ($environment === 'testing' && ! $profileIsExplicit) {
    $defaults = $profileDefaults['testing'];
} elseif (is_string($profile) && isset($profileDefaults[$profile])) {
    $defaults = $profileDefaults[$profile];
}

$cacheStore = env('CACHE_STORE', $defaults['store']);

// Vercel tidak memakai cache database: array cache hidup per request dan
// hilang saat cold start, tetapi tetap lebih aman daripada menulis ke file
// SQLite ephemeral. Nilai env yang salah tidak boleh memaksa profil ini.
if ($profile === 'vercel' && $cacheStore === 'database') {
    $cacheStore = 'array';
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the default cache store that will be used by the
    | framework. This connection is utilized if another isn't explicitly
    | specified when running a cache operation inside the application.
    |
    */

    'default' => $cacheStore,

    /*
    |--------------------------------------------------------------------------
    | Cache Stores
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the cache "stores" for your application as
    | well as their drivers. You may even define multiple stores for the
    | same cache driver to group types of items stored in your caches.
    |
    | Supported drivers: "array", "database", "file", "memcached",
    |                    "redis", "dynamodb", "octane",
    |                    "failover", "null"
    |
    */

    'stores' => [

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'database' => [
            'driver' => 'database',
            // SQLite default for local/VPS/Android. Vercel overrides this
            // with DB_CACHE_CONNECTION=libsql when a database-backed store is
            // requested; the profile default store itself is `array`.
            'connection' => env('DB_CACHE_CONNECTION', 'sqlite'),
            'table' => env('DB_CACHE_TABLE', 'cache'),
            // Follow the cache connection unless explicitly overridden.
            'lock_connection' => env('DB_CACHE_LOCK_CONNECTION', env('DB_CACHE_CONNECTION', 'sqlite')),
            'lock_table' => env('DB_CACHE_LOCK_TABLE', 'cache_locks'),
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],

        'memcached' => [
            'driver' => 'memcached',
            'persistent_id' => env('MEMCACHED_PERSISTENT_ID'),
            'sasl' => [
                env('MEMCACHED_USERNAME'),
                env('MEMCACHED_PASSWORD'),
            ],
            'options' => [
                // Memcached::OPT_CONNECT_TIMEOUT => 2000,
            ],
            'servers' => [
                [
                    'host' => env('MEMCACHED_HOST', '127.0.0.1'),
                    'port' => env('MEMCACHED_PORT', 11211),
                    'weight' => 100,
                ],
            ],
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],

        'dynamodb' => [
            'driver' => 'dynamodb',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'table' => env('DYNAMODB_CACHE_TABLE', 'cache'),
            'endpoint' => env('DYNAMODB_ENDPOINT'),
        ],

        'octane' => [
            'driver' => 'octane',
        ],

        'failover' => [
            'driver' => 'failover',
            'stores' => [
                'database',
                'array',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | When utilizing the APC, database, memcached, Redis, and DynamoDB cache
    | stores, there might be other applications using the same cache. For
    | that reason, you may prefix every cache key to avoid collisions.
    |
    */

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-cache-'),

];
