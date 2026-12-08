<?php

/*
 | Default queue per profil deployment (plan Appendix A / D5).
 |
 | QUEUE_CONNECTION tetap menjadi knob utama. Default profil:
 | - vps    : `database` (worker + scheduler selalu hidup).
 | - vercel : `database`; deployment Vercel wajib menyetel
 |            DB_QUEUE_CONNECTION=libsql (P6-02) agar jobs masuk Turso.
 | - android: `sync`, karena tablet offline tidak punya worker daemon;
 |            job database hanya akan menumpuk tanpa konsumen.
 | - testing: `sync` agar suite tidak membutuhkan worker.
 |
 | Pembacaan config terjadi saat config dimuat (bukan saat request), tanpa
 | closure, sehingga aman untuk `config:cache`.
 */

$environment = env('APP_ENV', 'production');
$profile = env('APP_PROFILE');
$profileIsExplicit = is_string($profile) && $profile !== '';

if (! $profileIsExplicit && in_array($environment, ['local', 'testing'], true)) {
    $profile = 'vps';
}

$profileDefaults = [
    'vps' => ['connection' => 'database'],
    'vercel' => ['connection' => 'database'],
    'android' => ['connection' => 'sync'],
    'testing' => ['connection' => 'sync'],
];

$defaults = $profileDefaults['vps'];

if ($environment === 'testing' && ! $profileIsExplicit) {
    $defaults = $profileDefaults['testing'];
} elseif (is_string($profile) && isset($profileDefaults[$profile])) {
    $defaults = $profileDefaults[$profile];
}

$queueConnection = env('QUEUE_CONNECTION', $defaults['connection']);

// Android adalah runtime satu tablet tanpa worker. Job database tidak akan
// pernah dikonsumsi, jadi profil ini selalu memakai driver sync.
if ($profile === 'android') {
    $queueConnection = 'sync';
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => $queueConnection,

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            // SQLite default for local/VPS/Android. Vercel sets
            // DB_QUEUE_CONNECTION=libsql via `.env.vercel.example`; keeping
            // the fallback DB-agnostic lets test runs boot a vercel profile
            // against SQLite without a Turso connection.
            'connection' => env('DB_QUEUE_CONNECTION', 'sqlite'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // Harus lebih besar dari LIMIT_EXPORT_JOB_TIMEOUT (default 1800)
            // dan --timeout worker, supaya ekspor besar (590k baris) tidak
            // diambil ulang worker lain saat masih berjalan.
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 1900),
            // Jangan dispatch job sebelum transaksi bisnis commit. Rollback
            // membatalkan callback sehingga tidak ada job untuk data gagal.
            'after_commit' => true,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
