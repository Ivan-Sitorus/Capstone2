<?php

namespace Tests\Feature\Profile;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Profiles\ProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Kontrak P3-04b/P3-04c: Android v1 memakai auto-login owner (D8) sehingga
 * route login/reset/recovery tidak boleh terdaftar. Logout tetap tersedia
 * sebagai route aman yang hanya kembali ke dashboard tanpa menghapus sesi
 * owner; tidak ada halaman login yang dibuat. Profil server tetap
 * mempertahankan route auth lengkap.
 */
class AndroidAuthRouteCutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Route auth yang tidak boleh ada di Android. `logout` sengaja tidak
     * termasuk: P3-04c mendaftarkannya sebagai route aman.
     *
     * @var list<string>
     */
    private const ANDROID_FORBIDDEN_AUTH_ROUTE_NAMES = [
        'kasir.login',
        'kasir.login.attempt',
        'kasir.forgot',
        'kasir.forgot.send',
        'kasir.reset.form',
        'kasir.reset.submit',
        'kasir.login.recovery',
        'kasir.login.recovery.attempt',
    ];

    /**
     * Route auth lengkap yang wajib tetap ada di profil server.
     *
     * @var list<string>
     */
    private const SERVER_AUTH_ROUTE_NAMES = [
        'kasir.login',
        'kasir.login.attempt',
        'kasir.forgot',
        'kasir.forgot.send',
        'kasir.reset.form',
        'kasir.reset.submit',
        'kasir.login.recovery',
        'kasir.login.recovery.attempt',
        'logout',
    ];

    /**
     * @var list<string>
     */
    private const ANDROID_FORBIDDEN_AUTH_URIS = [
        'kasir/login',
        'kasir/lupa-sandi',
        'kasir/reset-sandi',
        'kasir/pemulihan',
        'ubah-sandi',
    ];

    public function test_android_route_list_has_no_login_or_reset_routes_but_safe_logout(): void
    {
        $routes = $this->routeList('android');
        $names = array_values(array_filter(array_column($routes, 'name')));

        foreach (self::ANDROID_FORBIDDEN_AUTH_ROUTE_NAMES as $name) {
            $this->assertNotContains(
                $name,
                $names,
                "Route [{$name}] must not be registered on Android.",
            );
        }

        $this->assertNotContains('password.change', $names);
        $this->assertNotContains('password.change.update', $names);

        foreach ($routes as $route) {
            $uri = ltrim((string) $route['uri'], '/');

            foreach (self::ANDROID_FORBIDDEN_AUTH_URIS as $forbidden) {
                $this->assertFalse(
                    $uri === $forbidden || str_starts_with($uri, $forbidden.'/'),
                    "URI [{$uri}] must not be registered on Android.",
                );
            }
        }

        // P3-04c: logout aman dan halaman status fallback harus terdaftar,
        // tetapi bukan sebagai halaman login/recovery.
        $this->assertContains('logout', $names);
        $this->assertContains('kasir.auth-unavailable', $names);

        $routesByName = collect($routes)->keyBy('name');
        $this->assertSame(
            'kasir/autentikasi-tidak-tersedia',
            ltrim((string) $routesByName['kasir.auth-unavailable']['uri'], '/'),
        );

        // Route kasir tetap ada; hanya permukaan login/reset yang dipangkas.
        $this->assertContains('kasir.dashboard', $names);
        $this->assertSame(
            'kasir/dasbor',
            ltrim((string) $routesByName['kasir.dashboard']['uri'], '/'),
        );
        $this->assertContains('kasir.order.create', $names);
    }

    public function test_android_auth_paths_are_not_found_and_owner_can_open_cashier(): void
    {
        $probe = $this->probe('android');
        $results = collect($probe['results'])->keyBy(
            static fn (array $result): string => $result['method'].' '.$result['uri'],
        );

        $forbidden = [
            ['GET', '/kasir/login'],
            ['POST', '/kasir/login'],
            ['GET', '/kasir/lupa-sandi'],
            ['POST', '/kasir/lupa-sandi'],
            ['GET', '/kasir/reset-sandi/probe-token'],
            ['POST', '/kasir/reset-sandi'],
            ['GET', '/kasir/pemulihan'],
            ['POST', '/kasir/pemulihan'],
            ['GET', '/ubah-sandi'],
            ['POST', '/ubah-sandi'],
        ];

        foreach ($forbidden as [$method, $uri]) {
            $key = $method.' '.$uri;
            $this->assertTrue($results->has($key), "Probe did not run [{$key}].");
            $this->assertSame(
                404,
                $results[$key]['status'],
                "[{$key}] must be 404 on Android, never a login/recovery page.",
            );
        }

        // P3-04c: logout tidak boleh 500 dan tidak boleh menuju halaman login.
        foreach (['GET /logout', 'POST /logout'] as $key) {
            $this->assertTrue($results->has($key), "Probe did not run [{$key}].");
            $this->assertSame(302, $results[$key]['status'], "[{$key}] must redirect safely on Android.");
            $this->assertSame(
                '/kasir/dasbor',
                parse_url((string) $results[$key]['location'], PHP_URL_PATH),
                "[{$key}] must redirect to the dashboard, not a login route.",
            );
            $this->assertStringNotContainsString('/kasir/login', (string) $results[$key]['location']);
        }

        // RoleMiddleware juga tidak boleh memanggil route login Android bila
        // owner (admin) ditolak oleh daftar role yang hanya berisi cashier.
        $this->assertSame(302, $results['GET /__probe/role']['status']);
        $this->assertSame(
            '/kasir/autentikasi-tidak-tersedia',
            parse_url((string) $results['GET /__probe/role']['location'], PHP_URL_PATH),
        );

        // Owner auto-login harus lolos auth:web dan tidak diarahkan oleh
        // role:cashier/password.changed ke route yang sudah tidak ada.
        $this->assertTrue($probe['must_change_password']);
        $this->assertSame(200, $results['GET /kasir/dasbor']['status']);
        $this->assertSame(200, $results['GET /kasir/profil']['status']);
        $this->assertNull($results['GET /kasir/dasbor']['location']);
        $this->assertNull($results['GET /kasir/profil']['location']);

        $dashboard = collect($this->routeList('android'))->firstWhere('name', 'kasir.dashboard');

        $this->assertNotNull($dashboard);
        $this->assertContains('App\Http\Middleware\RoleMiddleware:admin,cashier', $dashboard['middleware']);
        $this->assertNotContains('App\Http\Middleware\EnsurePasswordChanged', $dashboard['middleware']);
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_keep_auth_routes(string $profile): void
    {
        $routes = $this->routeList($profile);
        $names = array_values(array_filter(array_column($routes, 'name')));

        foreach (self::SERVER_AUTH_ROUTE_NAMES as $name) {
            $this->assertContains($name, $names, "Route [{$name}] must exist on [{$profile}].");
        }

        $this->assertContains('password.change', $names);
        $this->assertContains('password.change.update', $names);
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_render_login_and_recovery_pages(string $profile): void
    {
        $this->useProfile($profile);

        $this->get('/kasir/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));

        $this->get('/kasir/lupa-sandi')->assertOk();
        $this->get('/kasir/pemulihan')->assertOk();
        $this->get('/ubah-sandi')->assertRedirect('/kasir/login');
    }

    public function test_vps_login_still_authenticates_a_cashier(): void
    {
        $cashier = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
            'must_change_password' => false,
        ]);

        $this->post('/kasir/login', [
            'email' => $cashier->email,
            'password' => 'password',
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertAuthenticatedAs($cashier, 'web');
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_logout_still_redirects_to_login(string $profile): void
    {
        $this->useProfile($profile);

        $cashier = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
            'must_change_password' => false,
        ]);

        $this->actingAs($cashier, 'web')
            ->post('/logout')
            ->assertRedirect('/kasir/login');

        $this->assertGuest('web');
    }

    public function test_android_logout_is_safe_and_keeps_the_owner_session(): void
    {
        $probe = $this->probe('android');
        $flow = $probe['logout_flow'];

        $this->assertIsArray($flow);
        $this->assertSame(302, $flow['status']);
        $this->assertSame(
            '/kasir/dasbor',
            parse_url((string) $flow['location'], PHP_URL_PATH),
        );
        $this->assertSame(200, $flow['dashboard_after_status']);
        $this->assertStringNotContainsString('/kasir/login', (string) $flow['body']);
        $this->assertStringNotContainsString('<form', strtolower((string) $flow['body']));

        // Route logout Android tidak menghapus sesi: ID sesi dan kedua guard
        // tetap sama setelah request logout.
        $this->assertSame($flow['before']['session'], $flow['after']['session']);
        $this->assertSame($flow['before']['web'], $flow['after']['web']);
        $this->assertSame($flow['before']['admin'], $flow['after']['admin']);
        $this->assertNotNull($flow['before']['web']);
        $this->assertSame($flow['before']['web'], $flow['before']['admin']);
    }

    public function test_android_auto_login_failure_redirects_safely_without_missing_route(): void
    {
        $probe = $this->probe('android', 'failed-owner');
        $results = collect($probe['results'])->keyBy(
            static fn (array $result): string => $result['method'].' '.$result['uri'],
        );

        $dashboard = $results['GET /kasir/dasbor'];
        $this->assertSame(302, $dashboard['status'], 'Auto-login failure must not become a 500.');
        $this->assertSame(
            '/kasir/autentikasi-tidak-tersedia',
            parse_url((string) $dashboard['location'], PHP_URL_PATH),
            'Auth redirect must use the registered Android fallback route.',
        );
        $this->assertStringNotContainsString('/kasir/login', (string) $dashboard['location']);

        $fallback = $results['GET /kasir/autentikasi-tidak-tersedia'];
        $this->assertSame(503, $fallback['status']);
        $this->assertStringNotContainsString('/kasir/login', (string) $fallback['body']);
        $this->assertStringNotContainsString('<form', strtolower((string) $fallback['body']));

        $roleFallback = $results['GET /__probe/role'];
        $this->assertSame(302, $roleFallback['status']);
        $this->assertSame(
            '/kasir/autentikasi-tidak-tersedia',
            parse_url((string) $roleFallback['location'], PHP_URL_PATH),
        );

        foreach (['GET /kasir/login', 'POST /kasir/login', 'GET /ubah-sandi'] as $key) {
            $this->assertSame(404, $results[$key]['status'], "[{$key}] must stay 404 on Android.");
        }

        foreach (['GET /logout', 'POST /logout'] as $key) {
            $this->assertSame(302, $results[$key]['status'], "[{$key}] must not fail when auto-login fails.");
            $this->assertSame(
                '/kasir/dasbor',
                parse_url((string) $results[$key]['location'], PHP_URL_PATH),
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serverProfiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
        ];
    }

    /**
     * @return array{
     *     mode: string,
     *     owner_id: int|string,
     *     must_change_password: bool,
     *     logout_flow: array{before: array{web: int|string|null, admin: int|string|null, session: string}, after: array{web: int|string|null, admin: int|string|null, session: string}, status: int, location: ?string, body: string, dashboard_after_status: int}|null,
     *     results: list<array{method: string, uri: string, status: int, location: ?string, body: string}>
     * }
     */
    private function probe(string $profile, string $mode = 'owner'): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/android_auth_probe.php', $mode],
            base_path(),
            $this->childEnvironment($profile),
            null,
            180,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('results', $result);

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function routeList(string $profile): array
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'route:list', '--json'],
            base_path(),
            $this->childEnvironment($profile),
            null,
            120,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $routes = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($routes);
        $this->assertNotEmpty($routes);

        return $routes;
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(string $profile): array
    {
        return [
            'APP_ENV' => 'testing',
            'APP_PROFILE' => $profile,
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            // Sesi database memungkinkan probe membuktikan logout Android
            // tidak menghapus sesi owner lintas request.
            'SESSION_DRIVER' => 'database',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
