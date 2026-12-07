<?php

/**
 * Test-only probe: boot the application with APP_PROFILE=android, migrate an
 * isolated in-memory SQLite database, then send real requests through the HTTP
 * kernel. The child process is intentional so routes are loaded under the
 * Android profile, not by swapping config after boot.
 */

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';

$app->make(ConsoleKernel::class)->bootstrap();

Artisan::call('migrate', ['--force' => true]);

// Owner sengaja memakai must_change_password=true untuk membuktikan bahwa
// middleware password.changed tidak lagi mengarahkan owner Android ke route
// ganti sandi yang tidak terdaftar.
$owner = User::query()->create([
    'name' => (string) config('auth.android_owner.name'),
    'email' => (string) config('auth.android_owner.email'),
    'password' => Hash::make('probe-password'),
    'role' => UserRole::Admin->value,
    'status' => UserStatus::Active->value,
    'must_change_password' => true,
]);

$kernel = $app->make(HttpKernel::class);

$cases = [
    ['GET', '/kasir/dashboard'],
    ['GET', '/kasir/profil'],
    ['GET', '/kasir/login'],
    ['POST', '/kasir/login'],
    ['GET', '/kasir/lupa-sandi'],
    ['POST', '/kasir/lupa-sandi'],
    ['GET', '/kasir/reset-sandi/probe-token'],
    ['POST', '/kasir/reset-sandi'],
    ['GET', '/kasir/pemulihan'],
    ['POST', '/kasir/pemulihan'],
    ['GET', '/logout'],
    ['POST', '/logout'],
    ['GET', '/ubah-sandi'],
    ['POST', '/ubah-sandi'],
];

$results = [];

foreach ($cases as [$method, $uri]) {
    $request = Request::create($uri, $method);
    $request->headers->set('Accept', 'text/html');

    $response = $kernel->handle($request);

    $results[] = [
        'method' => $method,
        'uri' => $uri,
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
    ];

    $kernel->terminate($request, $response);
}

echo json_encode([
    'owner_id' => $owner->getKey(),
    'must_change_password' => (bool) $owner->must_change_password,
    'results' => $results,
], JSON_THROW_ON_ERROR);
