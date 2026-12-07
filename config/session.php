<?php

use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Profil default dan override env
|--------------------------------------------------------------------------
|
| Nilai default di bawah dipilih saat config dimuat dari APP_PROFILE, sama
| dengan aturan di config/profiles.php: APP_PROFILE kosong hanya jatuh ke vps
| di environment local/testing. Setiap nilai tetap dapat ditimpa lewat env
| masing-masing; call site wajib membaca config('session.*') dan tidak boleh
| memanggil env() langsung.
|
| Matriks target:
| - vps     : database, lifetime 30, secure+encrypt
| - vercel  : cookie,   lifetime 30, secure+encrypt (APP_KEY wajib stabil)
| - android : database, lifetime 720, secure=false, encrypt=true
| - testing : array,    lifetime 120, secure=false, encrypt=false
|
| Vercel tidak memakai session database. Cookie session harus kecil dan
| APP_KEY tidak boleh berubah antar-deploy, karena payload cookie dienkripsi
| dengan kunci tersebut. Rotasi APP_KEY adalah tindakan insiden dan membuat
| semua cookie session lama tidak dapat didekripsi; jangan mempertahankan
| APP_PREVIOUS_KEYS selama rotasi insiden. Android memakai database session
| agar sesi tetap hidup setelah aplikasi ditutup;
| SESSION_EXPIRE_ON_CLOSE=false.
|
| Trusted proxy tidak dibaca di file ini. `bootstrap/app.php` hanya
| memercayai IP/CIDR eksplisit dari TRUSTED_PROXIES dan tidak memakai
| wildcard; lihat docs/security/secrets.md untuk aturan operasionalnya.
|
*/

$environment = env('APP_ENV', 'production');
$profile = env('APP_PROFILE');
$profileIsExplicit = is_string($profile) && $profile !== '';

if (! $profileIsExplicit && in_array($environment, ['local', 'testing'], true)) {
    $profile = 'vps';
}

$profileDefaults = [
    'vps' => [
        'driver' => 'database',
        'lifetime' => 30,
        'expire_on_close' => false,
        'encrypt' => true,
        'secure' => true,
    ],
    'vercel' => [
        'driver' => 'cookie',
        'lifetime' => 30,
        'expire_on_close' => false,
        'encrypt' => true,
        'secure' => true,
    ],
    'android' => [
        'driver' => 'database',
        'lifetime' => 720,
        'expire_on_close' => false,
        'encrypt' => true,
        'secure' => false,
    ],
    'testing' => [
        'driver' => 'array',
        'lifetime' => 120,
        'expire_on_close' => false,
        'encrypt' => false,
        'secure' => false,
    ],
];

$defaults = $environment === 'testing' && ! $profileIsExplicit
    ? $profileDefaults['testing']
    : ($profileDefaults[$profile] ?? $profileDefaults['vps']);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Session Driver
    |--------------------------------------------------------------------------
    |
    | This option determines the default session driver that is utilized for
    | incoming requests. Laravel supports a variety of storage options to
    | persist session data. Database storage is a great default choice.
    |
    | Override: SESSION_DRIVER. Vercel must keep the cookie default; do not
    | set SESSION_DRIVER=database on Vercel because the request filesystem and
    | per-request array cache cannot provide a durable server-side session.
    |
    | Supported: "file", "cookie", "database", "memcached",
    |            "redis", "dynamodb", "array"
    |
    */

    'driver' => env('SESSION_DRIVER', $defaults['driver']),

    /*
    |--------------------------------------------------------------------------
    | Session Lifetime
    |--------------------------------------------------------------------------
    |
    | Here you may specify the number of minutes that you wish the session
    | to be allowed to remain idle before it expires. If you want them
    | to expire immediately when the browser is closed then you may
    | indicate that via the expire_on_close configuration option.
    |
    | Override: SESSION_LIFETIME. Android intentionally keeps sessions for 720
    | minutes; VPS/Vercel use the shorter 30-minute default.
    |
    */

    'lifetime' => (int) env('SESSION_LIFETIME', $defaults['lifetime']),

    /*
    | Override: SESSION_EXPIRE_ON_CLOSE. Android must remain false so closing
    | the app does not discard the local database session.
    */
    'expire_on_close' => (bool) env('SESSION_EXPIRE_ON_CLOSE', $defaults['expire_on_close']),

    /*
    |--------------------------------------------------------------------------
    | Session Encryption
    |--------------------------------------------------------------------------
    |
    | This option allows you to easily specify that all of your session data
    | should be encrypted before it's stored. All encryption is performed
    | automatically by Laravel and you may use the session like normal.
    |
    | Override: SESSION_ENCRYPT. VPS/Vercel/Android default to true; testing
    | defaults to false for readable test payloads.
    |
    */

    'encrypt' => (bool) env('SESSION_ENCRYPT', $defaults['encrypt']),

    /*
    |--------------------------------------------------------------------------
    | Session File Location
    |--------------------------------------------------------------------------
    |
    | When utilizing the "file" session driver, the session files are placed
    | on disk. The default storage location is defined here; however, you
    | are free to provide another location where they should be stored.
    |
    */

    'files' => storage_path('framework/sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Connection
    |--------------------------------------------------------------------------
    |
    | When using the "database" or "redis" session drivers, you may specify a
    | connection that should be used to manage these sessions. This should
    | correspond to a connection in your database configuration options.
    |
    | Override: SESSION_CONNECTION. Ignored by the cookie driver, so Vercel
    | keeps this empty and never opens a session database connection.
    |
    */

    'connection' => env('SESSION_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Table
    |--------------------------------------------------------------------------
    |
    | When using the "database" session driver, you may specify the table to
    | be used to store sessions. Of course, a sensible default is defined
    | for you; however, you're welcome to change this to another table.
    |
    | Override: SESSION_TABLE. Only the database profiles (vps/android) use
    | this table; Vercel's cookie driver does not write to it.
    |
    */

    'table' => env('SESSION_TABLE', 'sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Cache Store
    |--------------------------------------------------------------------------
    |
    | When using one of the framework's cache driven session backends, you may
    | define the cache store which should be used to store the session data
    | between requests. This must match one of your defined cache stores.
    |
    | Override: SESSION_STORE.
    |
    | Affects: "dynamodb", "memcached", "redis"
    |
    */

    'store' => env('SESSION_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Session Sweeping Lottery
    |--------------------------------------------------------------------------
    |
    | Some session drivers must manually sweep their storage location to get
    | rid of old sessions from storage. Here are the chances that it will
    | happen on a given request. By default, the odds are 2 out of 100.
    |
    */

    'lottery' => [2, 100],

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Name
    |--------------------------------------------------------------------------
    |
    | Here you may change the name of the session cookie that is created by
    | the framework. Typically, you should not need to change this value
    | since doing so does not grant a meaningful security improvement.
    |
    | Override: SESSION_COOKIE.
    |
    */

    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Path
    |--------------------------------------------------------------------------
    |
    | The session cookie path determines the path for which the cookie will
    | be regarded as available. Typically, this will be the root path of
    | your application, but you're free to change this when necessary.
    |
    | Override: SESSION_PATH.
    |
    */

    'path' => env('SESSION_PATH', '/'),

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Domain
    |--------------------------------------------------------------------------
    |
    | This value determines the domain and subdomains the session cookie is
    | available to. By default, the cookie will be available to the root
    | domain without subdomains. Typically, this shouldn't be changed.
    |
    | Override: SESSION_DOMAIN.
    |
    */

    'domain' => env('SESSION_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | HTTPS Only Cookies
    |--------------------------------------------------------------------------
    |
    | By setting this option to true, session cookies will only be sent back
    | to the server if the browser has a HTTPS connection. This will keep
    | the cookie from being sent to you when it can't be done securely.
    |
    | Override: SESSION_SECURE_COOKIE. VPS/Vercel default true; Android/LAN
    | defaults false because the local app is served over HTTP.
    |
    */

    'secure' => (bool) env('SESSION_SECURE_COOKIE', $defaults['secure']),

    /*
    |--------------------------------------------------------------------------
    | HTTP Access Only
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will prevent JavaScript from accessing the
    | value of the cookie and the cookie will only be accessible through
    | the HTTP protocol. It's unlikely you should disable this option.
    |
    | Override: SESSION_HTTP_ONLY.
    |
    */

    'http_only' => (bool) env('SESSION_HTTP_ONLY', true),

    /*
    |--------------------------------------------------------------------------
    | Same-Site Cookies
    |--------------------------------------------------------------------------
    |
    | This option determines how your cookies behave when cross-site requests
    | take place, and can be used to mitigate CSRF attacks. By default, we
    | will set this value to "lax" to permit secure cross-site requests.
    |
    | See: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie#samesitesamesite-value
    |
    | Override: SESSION_SAME_SITE.
    |
    | Supported: "lax", "strict", "none", null
    |
    */

    'same_site' => env('SESSION_SAME_SITE', 'lax'),

    /*
    |--------------------------------------------------------------------------
    | Partitioned Cookies
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will tie the cookie to the top-level site for
    | a cross-site context. Partitioned cookies are accepted by the browser
    | when flagged "secure" and the Same-Site attribute is set to "none".
    |
    | Override: SESSION_PARTITIONED_COOKIE.
    |
    */

    'partitioned' => (bool) env('SESSION_PARTITIONED_COOKIE', false),

];
