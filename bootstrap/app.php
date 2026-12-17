<?php

use App\Enums\Capability;
use App\Http\Middleware\AndroidOwnerLogin;
use App\Http\Middleware\EnsureCustomerOrderOwnership;
use App\Http\Middleware\EnsureCustomerRequestOrigin;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureProfileCapability;
use App\Http\Middleware\EnsureSystemWritable;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrackCashierHistory;
use App\Profiles\ProfileManager;
use App\Support\ErrorPage;
use App\Support\Feature;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (Application $app): void {
            $profiles = $app->make(ProfileManager::class);

            // Route pelanggan hanya didaftarkan bila capability profil
            // mengizinkannya. Android mematikan `customer_web`, `customer_api`,
            // dan `receipt`, sehingga route tidak ada sama sekali dan semua
            // metode menghasilkan 404, bukan 405 dari route yang terdaftar.
            //
            // File customer-web memuat route /pelanggan/*, /pesanan/{order},
            // dan route API pelanggan /api/pesanan/*.
            // Muat bila salah satu capability yang dipakai file itu aktif;
            // setiap group tetap dijaga `profile.capability` sebagai lapisan
            // pertahanan kedua bila file suatu saat dimuat lebih luas.
            if ($profiles->can(Capability::CustomerWeb) || $profiles->can(Capability::Receipt)) {
                Route::middleware('web')->group(base_path('routes/customer-web.php'));
            }

            if ($profiles->can(Capability::CustomerApi)
                && Feature::enabled('customer_api', true)) {
                Route::middleware('api')->prefix('api')->group(base_path('routes/customer-api.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            AndroidOwnerLogin::class,
            HandleInertiaRequests::class,
            TrackCashierHistory::class,
            SecurityHeaders::class,
        ]);
        // Laravel's middleware priority sorter would otherwise move
        // Authenticate ahead of the appended Android auto-login middleware.
        // Keep auto-login after StartSession but before every auth guard.
        // Authenticate is matched through its AuthenticatesRequests interface.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, AndroidOwnerLogin::class);
        // The customer API endpoints live in routes/api.php, which does not
        // start a session by default. They need the same session (and the
        // cookie decryption that goes with it) as the web routes so order
        // ownership can be checked server-side.
        $middleware->group('customer.session', [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
        ]);

        // Hanya proxy yang dikonfigurasi boleh mengatur header X-Forwarded-*.
        // Kosongkan TRUSTED_PROXIES untuk deployment langsung tanpa proxy.
        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        )));

        $middleware->trustProxies(at: $trustedProxies === [] ? null : $trustedProxies);
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'customer.order' => EnsureCustomerOrderOwnership::class,
            'customer.origin' => EnsureCustomerRequestOrigin::class,
            'feature' => EnsureFeatureEnabled::class,
            'profile.capability' => EnsureProfileCapability::class,
            'password.changed' => EnsurePasswordChanged::class,
            'system.writable' => EnsureSystemWritable::class,
        ]);

        // The blanket `kasir/*` CSRF exemption was removed: Inertia and axios
        // send the XSRF-TOKEN automatically, so every state-changing web route
        // is now CSRF-verified. No endpoint needs a narrowed exemption.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $_exception, Request $request): Response {
            $status = $response->getStatusCode();

            if (! config('app.debug') && ErrorPage::supports($status)) {
                $page = ErrorPage::payload($request, $status);

                $errorResponse = match (true) {
                    // Protokol Inertia: kirim page JSON agar klien merender
                    // komponen Errors/Show tanpa memuat ulang dokumen penuh.
                    $request->header('X-Inertia') !== null => Inertia::render('Errors/Show', $page)
                        ->toResponse($request)
                        ->setStatusCode($status),
                    // API/JSON tidak boleh menerima HTML, termasuk saat route
                    // atau controller melempar exception.
                    $request->is('api/*') || $request->expectsJson() => response()->json(
                        ['message' => $page['title']],
                        $status,
                    ),
                    // Kunjungan web awal/kegagalan sebelum Inertia siap memakai
                    // Blade minimal tanpa dependensi Vite.
                    default => response()->view("errors.{$status}", ['status' => $status], $status),
                };

                // Kegagalan awal tidak mewarisi header dari exception aslinya;
                // salin Retry-After agar klien tetap tahu kapan boleh mencoba
                // lagi saat mode MAINTENANCE/READ_ONLY atau rate limit.
                foreach (['Retry-After', 'Allow', 'Cache-Control', 'Pragma'] as $header) {
                    if ($response->headers->has($header)) {
                        $errorResponse->headers->set($header, $response->headers->get($header));
                    }
                }

                $response = $errorResponse;
            }

            // Exception keluar dari middleware pipeline, jadi header keamanan
            // dipasang pada respons final (termasuk halaman error Inertia/Blade).
            SecurityHeaders::apply($response);

            return $response;
        });
    })->create();

/*
 * Laravel merges its own base configuration into the application config and
 * re-merges `database.connections` (LoadConfiguration::mergeableOptions()).
 * That would reintroduce the MySQL/MariaDB/PostgreSQL/SQL Server defaults this
 * SQLite-only runtime no longer supports, as well as the unused Redis block.
 * Disabling the whole framework configuration merge is not safe here because
 * the app relies on base defaults (for example view.compiled and
 * hashing.driver) that have no config file of their own. Remove only the
 * unsupported database keys, immediately after configuration is loaded and
 * before service providers are registered.
 */
$app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
    $config = $app->make('config');
    $database = $config->get('database', []);

    unset($database['redis']);

    $database['connections'] = array_diff_key(
        $database['connections'] ?? [],
        array_flip(['mysql', 'mariadb', 'pgsql', 'sqlsrv']),
    );

    $config->set('database', $database);
});

return $app;
