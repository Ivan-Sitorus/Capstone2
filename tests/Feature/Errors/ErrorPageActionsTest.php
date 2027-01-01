<?php

namespace Tests\Feature\Errors;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Profiles\ProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Matriks resolver area dan aksi halaman error web.
 *
 * Tampilan tidak boleh berbeda per area; area hanya memilih label dan CTA.
 */
class ErrorPageActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        $this->withoutVite();

        foreach ([403, 404, 405, 419, 429, 500, 503] as $status) {
            Route::get("/__errors/{$status}", function () use ($status) {
                $headers = in_array($status, [429, 503], true)
                    ? ['Retry-After' => '60']
                    : [];

                abort($status, '', $headers);
            });
        }

        Route::get('/kasir/__errors/503', function () {
            abort(503, '', ['Retry-After' => '60']);
        });

        foreach ([403, 404, 405, 419, 429, 500, 503] as $status) {
            Route::get("/pelanggan/__errors/{$status}", function () use ($status) {
                $headers = in_array($status, [429, 503], true)
                    ? ['Retry-After' => '60']
                    : [];

                abort($status, '', $headers);
            });
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function transientStatuses(): array
    {
        return [
            '419' => [419],
            '429' => [429],
            '500' => [500],
            '503' => [503],
        ];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function navigationStatuses(): array
    {
        return [
            '403' => [403],
            '404' => [404],
            '405' => [405],
        ];
    }

    public function test_guest_in_admin_area_gets_admin_login_action(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/admin/asdadsa');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        $this->assertSame('Masuk Admin', $actions[0]['label']);
        $this->assertSame(url('/admin/login'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
        $this->assertStringNotContainsString('/kasir/login', (string) $response->getContent());
    }

    public function test_guest_admin_blade_page_offers_admin_login_with_neutral_palette(): void
    {
        $response = $this->get('/admin/asdadsa');

        $response->assertNotFound()
            ->assertSee('Masuk Admin')
            ->assertSee('href="'.url('/admin/login').'"', false)
            ->assertSee('<title>Halaman Tidak Ditemukan</title>', false)
            ->assertDontSee('/kasir/login')
            ->assertDontSee('MinePOS')
            ->assertSee('#111827', false)
            ->assertDontSee('#C4531C', false);
    }

    public function test_authenticated_admin_on_404_gets_admin_dashboard_action(): void
    {
        $admin = $this->user(UserRole::Admin);

        // Panel admin memakai guard `admin`, bukan guard default `web`.
        $response = $this->actingAs($admin, 'admin')
            ->withHeader('X-Inertia', 'true')
            ->get('/__errors/404');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        $this->assertSame('Buka Admin', $actions[0]['label']);
        $this->assertStringContainsString('/admin', $actions[0]['href']);
        $this->assertSame(url('/admin'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
    }

    public function test_authenticated_cashier_gets_dashboard_and_new_order_actions(): void
    {
        $cashier = $this->user(UserRole::Cashier);

        $response = $this->actingAs($cashier, 'web')
            ->withHeader('X-Inertia', 'true')
            ->get('/__errors/404');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        $this->assertSame('Buka Dashboard', $actions[0]['label']);
        $this->assertSame(url('/kasir/dasbor'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);

        $this->assertSame('Pesanan Baru', $actions[1]['label']);
        $this->assertSame(url('/kasir/pesanan-baru'), $actions[1]['href']);
        $this->assertFalse($actions[1]['primary']);
    }

    public function test_guest_in_kasir_area_gets_kasir_login_action(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/kasir/xyz');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        $this->assertSame('Masuk Kasir', $actions[0]['label']);
        $this->assertSame(url('/kasir/login'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
    }

    public function test_guest_on_unknown_path_gets_no_action_on_vps_profile(): void
    {
        $inertia = $this->withHeader('X-Inertia', 'true')->get('/halaman-tidak-ada');

        $inertia->assertNotFound();

        $this->assertSame([], $inertia->json('props.actions'));
        $inertia->assertDontSee('Buka Menu');
        $inertia->assertDontSee('MinePOS');

        $blade = $this->get('/halaman-tidak-ada');

        $blade->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan')
            ->assertDontSee('Buka Menu')
            ->assertDontSee('/pelanggan/menu', false)
            ->assertDontSee('MinePOS');
    }

    public function test_guest_on_root_gets_no_action_on_vps_profile(): void
    {
        $inertia = $this->withHeader('X-Inertia', 'true')->get('/');

        $inertia->assertNotFound();

        $this->assertSame([], $inertia->json('props.actions'));
        $inertia->assertDontSee('Buka Menu');

        $blade = $this->get('/');

        $blade->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan')
            ->assertDontSee('Buka Menu')
            ->assertDontSee('/pelanggan/menu', false)
            ->assertDontSee('MinePOS');
    }

    public function test_android_unknown_path_never_links_to_customer_menu(): void
    {
        $this->useProfile('android');

        $blade = $this->get('/halaman-tidak-ada');

        $blade->assertNotFound()
            ->assertDontSee('Buka Menu')
            ->assertDontSee('/pelanggan', false)
            ->assertDontSee('/kasir/login', false)
            ->assertDontSee('/admin/login', false);

        $inertia = $this->withHeader('X-Inertia', 'true')->get('/__errors/404');

        $inertia->assertNotFound();

        $this->assertStringNotContainsString('/pelanggan', (string) $inertia->getContent());
        $this->assertStringNotContainsString('Buka Menu', (string) $inertia->getContent());
        $this->assertSame([], $inertia->json('props.actions'));
    }

    public function test_android_customer_path_never_offers_customer_menu(): void
    {
        $this->useProfile('android');

        $response = $this->withHeader('X-Inertia', 'true')->get('/pelanggan/tidak-ada');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        foreach ($actions as $action) {
            $this->assertStringNotContainsString('/pelanggan', $action['href']);
            $this->assertNotSame('Buka Menu', $action['label']);
        }

        $this->assertStringNotContainsString('Buka Menu', (string) $response->getContent());
    }

    public function test_android_authenticated_admin_keeps_admin_action_without_customer_links(): void
    {
        $this->useProfile('android');
        $admin = $this->user(UserRole::Admin);

        $response = $this->actingAs($admin, 'web')
            ->withHeader('X-Inertia', 'true')
            ->get('/__errors/404');

        $response->assertNotFound();

        $actions = $response->json('props.actions');

        $this->assertSame('Buka Admin', $actions[0]['label']);
        $this->assertSame(url('/admin'), $actions[0]['href']);
        $this->assertStringNotContainsString('/pelanggan', (string) $response->getContent());
    }

    #[DataProvider('transientStatuses')]
    public function test_transient_status_prioritizes_retry_with_current_url(int $status): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get("/__errors/{$status}?dari=uji");

        $response->assertStatus($status);

        $actions = $response->json('props.actions');

        $this->assertCount(1, $actions);
        $this->assertSame('Coba Lagi', $actions[0]['label']);
        $this->assertSame(url("/__errors/{$status}?dari=uji"), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
        $this->assertStringNotContainsString('Buka Menu', (string) $response->getContent());
    }

    public function test_transient_status_keeps_area_action_as_secondary(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/kasir/__errors/503');

        $response->assertStatus(503)->assertHeader('Retry-After', '60');

        $actions = $response->json('props.actions');

        $this->assertSame('Coba Lagi', $actions[0]['label']);
        $this->assertSame(url('/kasir/__errors/503'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);

        $this->assertSame('Masuk Kasir', $actions[1]['label']);
        $this->assertSame(url('/kasir/login'), $actions[1]['href']);
        $this->assertFalse($actions[1]['primary']);
    }

    #[DataProvider('navigationStatuses')]
    public function test_navigation_status_keeps_area_action_primary(int $status): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get("/pelanggan/__errors/{$status}");

        $response->assertStatus($status);

        $actions = $response->json('props.actions');

        $this->assertSame('Buka Menu', $actions[0]['label']);
        $this->assertSame(url('/pelanggan/menu'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
        $this->assertStringNotContainsString('Coba Lagi', (string) $response->getContent());
    }

    #[DataProvider('navigationStatuses')]
    public function test_navigation_status_on_unknown_path_has_no_actions(int $status): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get("/__errors/{$status}");

        $response->assertStatus($status);

        $this->assertSame([], $response->json('props.actions'));
        $response->assertDontSee('Buka Menu');
    }

    public function test_retryable_status_blade_fallback_renders_retry_action(): void
    {
        $response = $this->get('/__errors/500');

        $response->assertStatus(500)
            ->assertSee('Terjadi Kesalahan')
            ->assertSee('Coba Lagi')
            ->assertSee('href="'.url('/__errors/500').'"', false)
            ->assertDontSee('Buka Menu')
            ->assertDontSee('MinePOS');
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
