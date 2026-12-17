<?php

/**
 * Test-only probe: boot the application with APP_PROFILE=android, migrate an
 * isolated in-memory SQLite database, then send real requests through the HTTP
 * kernel. The child process is intentional so routes are loaded under the
 * Android profile, not by swapping config after boot.
 *
 * Modes:
 * - owner (default): active owner auto-login succeeds; verifies the safe
 *   logout route keeps the owner session and never serves a login page.
 * - failed-owner: active owner row is replaced by an inactive owner, forcing
 *   auto-login to fail; verifies auth redirects to the Android fallback page
 *   instead of calling the removed `kasir.login` route.
 */

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

require __DIR__.'/../../../../vendor/autoload.php';

$mode = $argv[1] ?? 'owner';
$failedOwner = $mode === 'failed-owner';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';

$app->make(ConsoleKernel::class)->bootstrap();

Artisan::call('migrate', ['--force' => true]);

// Owner sengaja memakai must_change_password=true untuk membuktikan bahwa
// middleware password.changed tidak lagi mengarahkan owner Android ke route
// ganti sandi yang tidak terdaftar. Mode failed-owner membuat owner tidak
// aktif supaya auto-login melewati request dan middleware auth harus
// mengarahkan ke fallback Android.
$owner = User::query()->create([
    'name' => (string) config('auth.android_owner.name'),
    'email' => (string) config('auth.android_owner.email'),
    'password' => Hash::make('probe-password'),
    'role' => UserRole::Admin->value,
    'status' => $failedOwner ? UserStatus::Inactive->value : UserStatus::Active->value,
    'must_change_password' => ! $failedOwner,
]);

// Route introspeksi test-only, didaftarkan setelah boot agar memakai group
// web yang sama (StartSession + auto-login). Tidak ada route produksi baru.
Route::middleware('web')->get('/__probe/session', function (Request $request) {
    return response()->json([
        'web' => Auth::guard('web')->id(),
        'admin' => Auth::guard('admin')->id(),
        'session' => $request->session()->getId(),
    ]);
});

// Route test-only untuk memaksa RoleMiddleware menolak owner (admin) dengan
// daftar role yang hanya berisi cashier. Membuktikan redirect role juga
// memakai fallback Android, bukan route('kasir.login') yang tidak ada.
Route::middleware(['web', 'auth:web', 'role:cashier'])
    ->get('/__probe/role', fn () => response('role-ok'));

$kernel = $app->make(HttpKernel::class);

/**
 * @param  array<string, string>  $cookies
 * @return array{method: string, uri: string, status: int, location: ?string, body: string, set_cookies: array<string, string>}
 */
$dispatch = function (string $method, string $uri, array $cookies = []) use ($kernel): array {
    $request = Request::create($uri, $method, [], $cookies);
    $request->headers->set('Accept', 'text/html');

    $response = $kernel->handle($request);

    $setCookies = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $setCookies[$cookie->getName()] = $cookie->getValue();
    }

    // Body hanya dibutuhkan untuk halaman status/logout dan introspeksi sesi;
    // halaman Inertia lain tidak perlu ikut memenuhi output JSON probe.
    $body = in_array($uri, ['/logout', '/kasir/autentikasi-tidak-tersedia', '/__probe/session'], true)
        ? (string) $response->getContent()
        : '';

    $result = [
        'method' => $method,
        'uri' => $uri,
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
        'body' => $body,
        'set_cookies' => $setCookies,
    ];

    $kernel->terminate($request, $response);

    return $result;
};

$logoutFlow = null;

if (! $failedOwner) {
    $before = $dispatch('GET', '/__probe/session');
    $cookies = $before['set_cookies'];

    $logout = $dispatch('GET', '/logout', $cookies);
    $cookies = array_merge($cookies, $logout['set_cookies']);

    $after = $dispatch('GET', '/__probe/session', $cookies);
    $cookies = array_merge($cookies, $after['set_cookies']);

    $dashboard = $dispatch('GET', '/kasir/dasbor', $cookies);

    $logoutFlow = [
        'before' => json_decode($before['body'], true, 512, JSON_THROW_ON_ERROR),
        'after' => json_decode($after['body'], true, 512, JSON_THROW_ON_ERROR),
        'status' => $logout['status'],
        'location' => $logout['location'],
        'body' => $logout['body'],
        'dashboard_after_status' => $dashboard['status'],
    ];
}

$cases = $failedOwner
    ? [
        ['GET', '/kasir/dasbor'],
        ['GET', '/kasir/profil'],
        ['GET', '/kasir/autentikasi-tidak-tersedia'],
        ['GET', '/__probe/role'],
        ['GET', '/logout'],
        ['POST', '/logout'],
        ['GET', '/kasir/login'],
        ['POST', '/kasir/login'],
        ['GET', '/ubah-sandi'],
    ]
    : [
        ['GET', '/kasir/dasbor'],
        ['GET', '/kasir/profil'],
        ['GET', '/__probe/role'],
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
    $results[] = $dispatch($method, $uri);
}

echo json_encode([
    'mode' => $mode,
    'owner_id' => $owner->getKey(),
    'must_change_password' => (bool) $owner->must_change_password,
    'logout_flow' => $logoutFlow,
    'results' => $results,
], JSON_THROW_ON_ERROR);
