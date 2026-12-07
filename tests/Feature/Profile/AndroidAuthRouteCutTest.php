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
 * Kontrak P3-04b: Android v1 memakai auto-login owner (D8) sehingga route
 * login/reset/recovery/logout kasir tidak boleh terdaftar. Profil server tetap
 * mempertahankan route tersebut.
 */
class AndroidAuthRouteCutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private const AUTH_ROUTE_NAMES = [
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
    private const AUTH_URIS = [
        'kasir/login',
        'kasir/lupa-sandi',
        'kasir/reset-sandi',
        'kasir/pemulihan',
        'logout',
        'ubah-sandi',
    ];

    public function test_android_route_list_has_no_auth_route_names_or_uris(): void
    {
        $routes = $this->routeList('android');
        $names = array_values(array_filter(array_column($routes, 'name')));

        foreach (self::AUTH_ROUTE_NAMES as $name) {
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

            foreach (self::AUTH_URIS as $forbidden) {
                $this->assertFalse(
                    $uri === $forbidden || str_starts_with($uri, $forbidden.'/'),
                    "URI [{$uri}] must not be registered on Android.",
                );
            }
        }

        // Route kasir tetap ada; hanya permukaan auth yang dipangkas.
        $this->assertContains('kasir.dashboard', $names);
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
            ['GET', '/logout'],
            ['POST', '/logout'],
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

        // Owner auto-login harus lolos auth:web dan tidak diarahkan oleh
        // role:cashier/password.changed ke route yang sudah tidak ada.
        $this->assertTrue($probe['must_change_password']);
        $this->assertSame(200, $results['GET /kasir/dashboard']['status']);
        $this->assertSame(200, $results['GET /kasir/profil']['status']);
        $this->assertNull($results['GET /kasir/dashboard']['location']);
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

        foreach (self::AUTH_ROUTE_NAMES as $name) {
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
     * @return array{owner_id: int|string, must_change_password: bool, results: list<array{method: string, uri: string, status: int, location: ?string}>}
     */
    private function probe(string $profile): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/android_auth_probe.php'],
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
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
