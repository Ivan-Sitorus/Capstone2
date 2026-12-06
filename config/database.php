<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Runtime only supports the SQLite family: `sqlite` for local/VPS/Android
    | and `libsql` for remote Turso. Other database drivers are not part of
    | the supported runtime matrix.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            // SQLite: WAL + busy timeout supaya pembaca tidak gagal saat penulis aktif.
            'busy_timeout' => env('DB_SQLITE_BUSY_TIMEOUT', 5000),
            'journal_mode' => env('DB_SQLITE_JOURNAL_MODE', 'WAL'),
            'synchronous' => env('DB_SQLITE_SYNCHRONOUS', 'NORMAL'),
            'transaction_mode' => env('DB_SQLITE_TRANSACTION_MODE', 'IMMEDIATE'),
        ],

        /*
        | libSQL/Turso slot for the `vercel` profile. The concrete driver
        | package is selected by the P1-10/G1 spike (candidate B:
        | tursodatabase/turso-driver-laravel). `authToken` is the key used by
        | that driver; the TURSO_* env names remain provisional until the
        | spike verifies them against the pinned driver version.
        | [PERLU VERIFIKASI: DB Engineer, P1-10/G1]
        */
        'libsql' => [
            'driver' => 'libsql',
            'url' => env('TURSO_DATABASE_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'authToken' => env('TURSO_AUTH_TOKEN'),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

];
