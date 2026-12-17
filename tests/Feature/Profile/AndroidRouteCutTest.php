<?php

namespace Tests\Feature\Profile;

use App\Profiles\ProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AndroidRouteCutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Route names owned by the customer surface. None of these may exist in an
     * Android route table.
     *
     * @var list<string>
     */
    private const CUSTOMER_ROUTE_NAMES = [
        'customer.login',
        'customer.login.attempt',
        'customer.entry',
        'customer.identity',
        'customer.identity.submit',
        'customer.menu',
        'customer.cart',
        'customer.history',
        'customer.about',
        'customer.payment.choose',
        'customer.payment.qris',
        'customer.order.store',
        'customer.payment.cash',
        'customer.payment.qris-init',
        'customer.payment.qris-proof',
        'order.show',
    ];

    /**
     * Setiap metode pada setiap permukaan pelanggan harus 404 di Android.
     * Probe berjalan di proses terpisah supaya route benar-benar dimuat dengan
     * APP_PROFILE=android, bukan hanya mengganti config setelah boot.
     */
    public function test_android_returns_not_found_for_every_method_on_customer_surfaces(): void
    {
        $results = $this->probe('android');

        $this->assertNotEmpty($results);

        foreach ($results as $result) {
            $this->assertSame(
                404,
                $result['status'],
                "{$result['method']} {$result['uri']} must be 404 on Android.",
            );
        }
    }

    public function test_android_route_list_does_not_register_customer_routes(): void
    {
        $routes = $this->routeList('android');
        $names = array_filter(array_column($routes, 'name'));

        // Android memakai auto-login owner; route auth kasir sudah dipangkas
        // oleh P3-04b. Route kasir sendiri tetap harus terdaftar.
        $this->assertNotContains('kasir.login', $names);
        $this->assertContains('kasir.dashboard', $names);

        foreach (self::CUSTOMER_ROUTE_NAMES as $name) {
            $this->assertNotContains($name, $names, "Route [{$name}] must not be registered on Android.");
        }

        foreach ($routes as $route) {
            $uri = ltrim((string) $route['uri'], '/');

            $this->assertFalse(
                $uri === 'pelanggan'
                || str_starts_with($uri, 'pelanggan/')
                || $uri === 'pesanan'
                || str_starts_with($uri, 'pesanan/')
                || $uri === 'api/pesanan'
                || str_starts_with($uri, 'api/pesanan/'),
                "URI [{$uri}] must not be registered on Android.",
            );
        }
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_keep_customer_routes(string $profile): void
    {
        $routes = $this->routeList($profile);
        $names = array_filter(array_column($routes, 'name'));

        foreach (self::CUSTOMER_ROUTE_NAMES as $name) {
            $this->assertContains($name, $names, "Route [{$name}] must exist on [{$profile}].");
        }
    }

    #[DataProvider('serverProfiles')]
    public function test_customer_web_returns_success_or_redirect_on_server_profiles(string $profile): void
    {
        $this->useProfile($profile);

        $this->get('/pelanggan')->assertOk();
        $this->get('/pelanggan/login')->assertStatus(302);
        $this->get('/pelanggan/identitas')->assertStatus(302);
    }

    #[DataProvider('serverProfiles')]
    public function test_customer_api_is_reachable_on_server_profiles(string $profile): void
    {
        $this->useProfile($profile);

        // Empty payload passes profile/feature gates and fails validation (422),
        // proving the route exists and is not 404/405.
        $this->postJson('/api/pesanan', [])->assertStatus(422);
    }

    public function test_customer_web_feature_remains_a_server_kill_switch(): void
    {
        config(['features.customer_web' => false]);

        $this->get('/pelanggan')->assertNotFound();
        $this->get('/pelanggan/login')->assertNotFound();
    }

    public function test_customer_routes_retain_profile_capability_middleware_as_defense_in_depth(): void
    {
        $expectations = [
            'customer.entry' => 'profile.capability:customer_web',
            'customer.login' => 'profile.capability:customer_web',
            'customer.order.store' => 'profile.capability:customer_api',
            'customer.payment.qris-proof' => 'profile.capability:customer_api',
            'order.show' => 'profile.capability:receipt',
        ];

        foreach ($expectations as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "Route [{$name}] must exist.");
            $this->assertContains(
                $middleware,
                $route->gatherMiddleware(),
                "Route [{$name}] must keep [{$middleware}].",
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
     * @return list<array{method: string, uri: string, status: int}>
     */
    private function probe(string $profile): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/route_probe.php'],
            base_path(),
            $this->childEnvironment($profile),
            null,
            120,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($results);

        return $results;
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
