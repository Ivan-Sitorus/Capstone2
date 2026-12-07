<?php

use App\Models\User;

/*
 | Profil default auth. Nilai dibaca saat config dimuat (bukan saat request)
 | agar tetap benar setelah `config:cache`, dan tetap dapat ditimpa lewat env.
 |
 | Vercel memakai cache array per-request tetapi rate limit wajib durabel:
 | default store adalah database/rate_limits, bukan array. Binding limiter
 | yang membaca kontrak ini berada di luar file P3-10. VPS/Android tetap
 | memakai cache database; testing memakai array agar tidak menyentuh DB.
 */

$environment = env('APP_ENV', 'production');
$profile = env('APP_PROFILE');
$profileIsExplicit = is_string($profile) && $profile !== '';
$isTestingDefaults = $environment === 'testing' && ! $profileIsExplicit;
$isVercel = $profile === 'vercel';

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'admin' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    | Override: AUTH_PASSWORD_EXPIRE / AUTH_PASSWORD_THROTTLE (seconds).
    | Session invalidation is not a broker option: Laravel emits the
    | PasswordReset event after a successful reset and
    | AppServiceProvider listens with InvalidateSessionsOnPasswordReset
    | (AuthSessionInvalidator). The listener is a no-op for cookie sessions
    | on Vercel because there is no server-side session store to delete;
    | remember_token rotation is handled by PasswordResetService.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => (int) env('AUTH_PASSWORD_EXPIRE', 60),
            'throttle' => (int) env('AUTH_PASSWORD_THROTTLE', 60),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiter Store
    |--------------------------------------------------------------------------
    |
    | Laravel's RateLimiter normally uses cache.limiter (falling back to the
    | default cache store). Vercel's default cache is array per-request, so
    | that fallback would reset login/reset limits on every request. The
    | durable target is the rate_limits table from P2-04. This config freezes
    | the expected store and table for the limiter binding owned outside
    | P3-10; tests reject a Vercel configuration that silently falls back to
    | array cache.
    |
    | Override: RATE_LIMIT_STORE / RATE_LIMIT_TABLE.
    |
    */

    'rate_limiter' => [
        'store' => env('RATE_LIMIT_STORE', $isTestingDefaults ? 'array' : 'database'),
        'table' => env('RATE_LIMIT_TABLE', $isVercel ? 'rate_limits' : 'cache'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Android Device Owner
    |--------------------------------------------------------------------------
    |
    | Android v1 intentionally has no app login/PIN (D8). The
    | AndroidOwnerLogin middleware logs this owner into the web and admin
    | guards. Values are read here (not with env() at request time) so they
    | survive `config:cache`. No password is requested from the user; if the
    | owner does not exist yet, the middleware creates it with a random
    | unusable password. AndroidSeeder (P2-06) is the normal creation path.
    |
    */

    'android_owner' => [
        'name' => env('ANDROID_OWNER_NAME', 'Pemilik MinePOS'),
        'email' => env('ANDROID_OWNER_EMAIL', 'owner@minepos.local'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Authentication Timebox
    |--------------------------------------------------------------------------
    |
    | Laravel's auth and password-broker managers hold credential checks inside
    | a minimum timebox, which reduces timing differences between existing and
    | missing accounts. The framework default is 200000 microseconds.
    |
    | Override: AUTH_TIMEBOX_DURATION (microseconds).
    |
    */

    'timebox_duration' => (int) env('AUTH_TIMEBOX_DURATION', 200000),

];
