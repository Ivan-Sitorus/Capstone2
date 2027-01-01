<?php

namespace Tests\Feature\Errors;

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErrorPageTest extends TestCase
{
    /**
     * Route uji kecil supaya setiap status bisa dipicu tanpa bergantung pada
     * kondisi database atau sesi tertentu.
     */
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

        Route::get('/__errors/500-detail', function () {
            throw new \RuntimeException('rahasia-internal-server');
        });

        Route::get('/api/__errors/403', fn () => abort(403));
        Route::middleware('web')->get('/__errors/inertia-ok', fn () => response('ok'));
        Route::get('/kasir/__errors/403', fn () => abort(403));
        Route::get('/pelanggan/__errors/403', fn () => abort(403));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function webStatuses(): array
    {
        return [
            '403' => [403, 'Akses Ditolak'],
            '404' => [404, 'Halaman Tidak Ditemukan'],
            '405' => [405, 'Metode Tidak Diizinkan'],
            '419' => [419, 'Sesi Kedaluwarsa'],
            '429' => [429, 'Terlalu Banyak Permintaan'],
            '500' => [500, 'Terjadi Kesalahan'],
            '503' => [503, 'Layanan Tidak Tersedia'],
        ];
    }

    #[DataProvider('webStatuses')]
    public function test_web_inertia_requests_render_error_page_component(int $status, string $title): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get("/__errors/{$status}");

        $response->assertStatus($status)
            ->assertHeader('X-Inertia', 'true');

        $this->assertSame('Errors/Show', $response->json('component'));
        $this->assertSame($status, $response->json('props.status'));
        $this->assertSame($title, $response->json('props.title'));
        $this->assertNotEmpty($response->json('props.description'));
        $this->assertIsArray($response->json('props.actions'));
        $response->assertDontSee('MinePOS');
        $this->assertSecurityHeaders($response);
    }

    #[DataProvider('webStatuses')]
    public function test_web_non_inertia_requests_render_blade_fallback(int $status, string $title): void
    {
        $response = $this->get("/__errors/{$status}");

        $response->assertStatus($status)
            ->assertSee($title)
            ->assertSee((string) $status)
            ->assertSee("<title>{$title}</title>", false)
            ->assertDontSee('MinePOS')
            ->assertDontSee('error-page__brand', false);

        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('/build/', (string) $response->getContent());
        $this->assertSecurityHeaders($response);
    }

    public function test_unknown_web_route_uses_blade_fallback(): void
    {
        $response = $this->get('/halaman-yang-benar-benar-tidak-ada');

        $response->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan')
            ->assertSee('<title>Halaman Tidak Ditemukan</title>', false)
            ->assertDontSee('MinePOS')
            ->assertDontSee('Buka Menu');

        $unknownInertia = $this->withHeader('X-Inertia', 'true')->get('/halaman-yang-benar-benar-tidak-ada');

        $unknownInertia->assertNotFound()
            ->assertJsonPath('props.actions', [])
            ->assertDontSee('MinePOS');

        $this->assertSecurityHeaders($response);
    }

    public function test_root_web_route_renders_clean_404_without_actions_or_brand(): void
    {
        $response = $this->get('/');

        $response->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan')
            ->assertSee('<title>Halaman Tidak Ditemukan</title>', false)
            ->assertDontSee('MinePOS')
            ->assertDontSee('Buka Menu')
            ->assertDontSee('error-page__brand', false)
            ->assertDontSee('/pelanggan/menu', false);

        $inertia = $this->withHeader('X-Inertia', 'true')->get('/');

        $inertia->assertNotFound()
            ->assertJsonPath('props.actions', [])
            ->assertJsonPath('props.title', 'Halaman Tidak Ditemukan')
            ->assertDontSee('MinePOS');

        $this->assertSecurityHeaders($response);
    }

    public function test_server_error_fallback_does_not_leak_exception_details(): void
    {
        $response = $this->get('/__errors/500-detail');

        $response->assertStatus(500)
            ->assertSee('Terjadi Kesalahan')
            ->assertDontSee('rahasia-internal-server')
            ->assertDontSee('RuntimeException');
    }

    public function test_inertia_server_error_page_does_not_leak_exception_details(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/__errors/500-detail');

        $response->assertStatus(500)
            ->assertJsonPath('component', 'Errors/Show')
            ->assertJsonPath('props.title', 'Terjadi Kesalahan');

        $this->assertStringNotContainsString('rahasia-internal-server', (string) $response->getContent());
        $this->assertStringNotContainsString('RuntimeException', (string) $response->getContent());
    }

    public function test_customer_error_page_offers_menu_action(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/pelanggan/__errors/403');

        $response->assertStatus(403);

        $actions = $response->json('props.actions');

        $this->assertSame('Buka Menu', $actions[0]['label']);
        $this->assertSame(url('/pelanggan/menu'), $actions[0]['href']);
        $this->assertTrue($actions[0]['primary']);
    }

    public function test_customer_blade_error_page_offers_menu_action_without_brand(): void
    {
        $response = $this->get('/pelanggan/__errors/403');

        $response->assertForbidden()
            ->assertSee('Buka Menu')
            ->assertSee('href="'.url('/pelanggan/menu').'"', false)
            ->assertSee('<title>Akses Ditolak</title>', false)
            ->assertDontSee('MinePOS');
    }

    public function test_cashier_error_page_offers_login_action_for_guests(): void
    {
        $response = $this->withHeader('X-Inertia', 'true')->get('/kasir/__errors/403');

        $response->assertStatus(403);

        $actions = $response->json('props.actions');

        $this->assertSame('Masuk Kasir', $actions[0]['label']);
        $this->assertSame(url('/kasir/login'), $actions[0]['href']);
    }

    public function test_api_not_found_is_json_not_html(): void
    {
        $response = $this->getJson('/api/tidak-ada');

        $response->assertNotFound()
            ->assertJson(['message' => 'Halaman Tidak Ditemukan']);

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('<html', strtolower((string) $response->getContent()));
        $this->assertSecurityHeaders($response);
    }

    public function test_api_forbidden_is_json_not_html(): void
    {
        $response = $this->getJson('/api/__errors/403');

        $response->assertForbidden()
            ->assertJson(['message' => 'Akses Ditolak']);

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('<html', strtolower((string) $response->getContent()));
    }

    public function test_api_server_error_is_json_without_exception_details(): void
    {
        Route::get('/api/__errors/500-detail', function () {
            throw new \RuntimeException('rahasia-api-server');
        });

        $response = $this->getJson('/api/__errors/500-detail');

        $response->assertStatus(500)
            ->assertJson(['message' => 'Terjadi Kesalahan']);

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $response->assertDontSee('rahasia-api-server');
        $response->assertDontSee('RuntimeException');
    }

    public function test_validation_errors_remain_json_validation_responses(): void
    {
        $response = $this->postJson(route('customer.order.store'), []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_name', 'items']);

        $this->assertStringNotContainsString('<html', strtolower((string) $response->getContent()));
    }

    public function test_inertia_asset_version_mismatch_remains_protocol_response(): void
    {
        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'stale-version',
        ])->get('/__errors/inertia-ok');

        $response->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/__errors/inertia-ok'));

        $this->assertStringNotContainsString('Errors/Show', (string) $response->getContent());
    }

    public function test_api_path_without_json_accept_header_still_receives_json(): void
    {
        $response = $this->get('/api/tidak-ada');

        $response->assertNotFound()
            ->assertJson(['message' => 'Halaman Tidak Ditemukan']);

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    public function test_method_not_allowed_error_preserves_allow_header(): void
    {
        $response = $this->put('/kasir/login');

        $response->assertStatus(405)
            ->assertHeader('Allow', 'GET, HEAD, POST')
            ->assertSee('Metode Tidak Diizinkan');
    }

    public function test_retry_after_header_is_preserved_on_web_error_pages(): void
    {
        $response = $this->get('/__errors/429');

        $response->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertSee('Terlalu Banyak Permintaan');
    }

    public function test_retry_after_header_is_preserved_on_api_error_pages(): void
    {
        $response = $this->getJson('/__errors/503');

        $response->assertStatus(503)
            ->assertHeader('Retry-After', '60')
            ->assertJson(['message' => 'Layanan Tidak Tersedia']);
    }

    public function test_json_request_to_non_api_route_is_not_hijacked_into_html(): void
    {
        $response = $this->getJson('/__errors/404');

        $response->assertNotFound();

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    private function assertSecurityHeaders(TestResponse $response): void
    {
        $response->assertHeader('Content-Security-Policy');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader(
            'Permissions-Policy',
            'camera=(self), microphone=(), geolocation=(), payment=(), usb=()',
        );
    }
}
