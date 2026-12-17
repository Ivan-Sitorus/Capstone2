<?php

/**
 * Test-only probe for P7-03. Boots the app with APP_PROFILE=android (set by
 * the parent test), migrates an isolated in-memory SQLite database, then sends
 * real requests through the HTTP kernel so the android landing route and the
 * cashier middleware run with the production route table.
 *
 * Modes:
 * - first-boot (default): dashboard request twice; reports row counts after
 *   each request, terminal identity, and the configured start_url.
 * - inactive-owner: an inactive owner forces auto-login to fail; reports the
 *   redirect target and the fallback page body.
 */

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../../../vendor/autoload.php';

$mode = $argv[1] ?? 'first-boot';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

Artisan::call('migrate', ['--force' => true]);

if ($mode === 'inactive-owner') {
    User::query()->create([
        'name' => (string) config('auth.android_owner.name'),
        'email' => (string) config('auth.android_owner.email'),
        'password' => Hash::make('probe-password'),
        'role' => UserRole::Admin->value,
        'status' => UserStatus::Inactive->value,
        'must_change_password' => false,
    ]);
}

$kernel = $app->make(HttpKernel::class);

/**
 * Read the Inertia component name from the server-rendered data-page payload.
 */
$component = static function (string $body): ?string {
    if (preg_match('/<script data-page="app"[^>]*>(.*?)<\/script>/s', $body, $matches) !== 1) {
        return null;
    }

    $page = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

    return is_string($page['component'] ?? null) ? $page['component'] : null;
};

/**
 * @return array{status:int, location:?string, body:string}
 */
$dispatch = function (string $uri) use ($kernel): array {
    $request = Request::create($uri, 'GET');
    $request->headers->set('Accept', 'text/html');

    $response = $kernel->handle($request);

    return [
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
        'body' => (string) $response->getContent(),
    ];
};

$counts = function (): array {
    $settings = DB::table('app_settings')->pluck('value', 'key');
    $terminal = $settings->get('terminal.active_writer');
    $decodedTerminal = is_string($terminal)
        ? json_decode($terminal, true, 512, JSON_THROW_ON_ERROR)
        : null;
    $owner = DB::table('users')->orderBy('id')->first();

    return [
        'users' => DB::table('users')->count(),
        'app_settings' => DB::table('app_settings')->count(),
        'setting_keys' => $settings->keys()->sort()->values()->all(),
        'owner_email' => $owner?->email,
        'owner_role' => $owner?->role,
        'owner_status' => $owner?->status,
        'owner_must_change_password' => $owner?->must_change_password,
        'terminal' => $decodedTerminal,
        'device_id' => $settings->get('android.device_id'),
        'bootstrap_marker' => $settings->get('android.bootstrap.version'),
    ];
};

if ($mode === 'inactive-owner') {
    $dashboard = $dispatch('/kasir/dasbor');
    $fallback = $dispatch('/kasir/autentikasi-tidak-tersedia');

    echo json_encode([
        'mode' => $mode,
        'start_url' => (string) config('nativephp.start_url'),
        'dashboard' => $dashboard,
        'fallback' => $fallback,
        'counts' => $counts(),
    ], JSON_THROW_ON_ERROR);

    exit(0);
}

$first = $dispatch('/kasir/dasbor');
$countsAfterFirst = $counts();

$second = $dispatch('/kasir/dasbor');
$countsAfterSecond = $counts();

echo json_encode([
    'mode' => $mode,
    'start_url' => (string) config('nativephp.start_url'),
    'first' => [
        'status' => $first['status'],
        'location' => $first['location'],
        'component' => $component($first['body']),
    ],
    'second' => [
        'status' => $second['status'],
        'location' => $second['location'],
        'component' => $component($second['body']),
    ],
    'counts_after_first' => $countsAfterFirst,
    'counts_after_second' => $countsAfterSecond,
], JSON_THROW_ON_ERROR);
