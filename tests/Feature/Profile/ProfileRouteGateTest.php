<?php

namespace Tests\Feature\Profile;

use App\Http\Middleware\EnsureProfileCapability;
use App\Profiles\ProfileManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileRouteGateTest extends TestCase
{
    /**
     * Route harness khusus test. Tidak ada route produksi yang diedit atau
     * didaftarkan di sini; setiap route hanya hidup selama test berjalan.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__profile-gate/single', fn () => response('single'))
            ->middleware('profile.capability:customer_web');

        // Beberapa capability diminta sekaligus; semuanya wajib aktif (AND).
        Route::get('/__profile-gate/multi', fn () => response('multi'))
            ->middleware('profile.capability:customer_web,exports');

        Route::get('/__profile-gate/multi-reversed', fn () => response('multi-reversed'))
            ->middleware('profile.capability:exports,customer_web');

        Route::get('/__profile-gate/multi-with-unknown', fn () => response('multi-with-unknown'))
            ->middleware('profile.capability:customer_web,not_a_capability');

        Route::get('/__profile-gate/unknown', fn () => response('unknown'))
            ->middleware('profile.capability:not_a_capability');

        Route::get('/__profile-gate/no-parameter', fn () => response('no-parameter'))
            ->middleware('profile.capability');

        Route::get('/__profile-gate/empty-parameter', fn () => response('empty-parameter'))
            ->middleware('profile.capability:');
    }

    public function test_alias_profile_capability_resolves_to_the_middleware(): void
    {
        $this->assertSame(
            EnsureProfileCapability::class,
            $this->app['router']->getMiddleware()['profile.capability'] ?? null,
        );
    }

    #[DataProvider('profilesWithCustomerWeb')]
    public function test_customer_web_route_is_accessible_when_capability_is_enabled(string $profile): void
    {
        $this->useProfile($profile);

        $this->get('/__profile-gate/single')
            ->assertOk()
            ->assertSee('single');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function profilesWithCustomerWeb(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
        ];
    }

    public function test_customer_web_route_is_not_found_on_android(): void
    {
        $this->useProfile('android');

        $this->get('/__profile-gate/single')->assertNotFound();
    }

    #[DataProvider('profiles')]
    public function test_unknown_capability_fails_closed_on_every_profile(string $profile): void
    {
        $this->useProfile($profile);

        $this->get('/__profile-gate/unknown')->assertNotFound();
    }

    #[DataProvider('profiles')]
    public function test_missing_capability_parameter_fails_closed_on_every_profile(string $profile): void
    {
        $this->useProfile($profile);

        $this->get('/__profile-gate/no-parameter')->assertNotFound();
        $this->get('/__profile-gate/empty-parameter')->assertNotFound();
    }

    /**
     * Semantik multiple capability adalah ALL required (AND), bukan any.
     * vps mengaktifkan customer_web + exports; matriks vercel di test ini
     * dipersempit agar exports false, sehingga satu capability yang mati
     * menutup route meski capability lainnya aktif.
     */
    public function test_multiple_capabilities_require_all_of_them_regardless_of_order(): void
    {
        $this->useProfile('vps');

        $this->get('/__profile-gate/multi')
            ->assertOk()
            ->assertSee('multi');
        $this->get('/__profile-gate/multi-reversed')
            ->assertOk()
            ->assertSee('multi-reversed');

        config(['profiles.profiles.vercel.capabilities.exports' => false]);
        $this->useProfile('vercel');

        $this->get('/__profile-gate/multi')
            ->assertNotFound();
        $this->get('/__profile-gate/multi-reversed')
            ->assertNotFound();
    }

    public function test_unknown_capability_in_multiple_list_fails_closed(): void
    {
        $this->useProfile('vps');

        $this->get('/__profile-gate/multi-with-unknown')->assertNotFound();
    }

    public function test_existing_application_routes_still_boot(): void
    {
        $exitCode = Artisan::call('route:list', ['--json' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);

        $routes = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($routes);
        $this->assertNotEmpty($routes);
        $this->assertContains('kasir.login', array_column($routes, 'name'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function profiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
            'android' => ['android'],
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
