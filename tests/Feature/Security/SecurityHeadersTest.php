<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_inertia_web_response_includes_security_headers(): void
    {
        $response = $this->get('/kasir/login');

        $response->assertOk();
        $this->assertSecurityHeaders($response);

        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' 'unsafe-eval'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringNotContainsString('localhost', $csp);
    }

    public function test_local_development_csp_omits_invalid_ipv6_wildcard_sources(): void
    {
        $this->app['env'] = 'local';

        $method = new ReflectionMethod(SecurityHeaders::class, 'contentSecurityPolicy');
        $method->setAccessible(true);

        $csp = $method->invoke(null);

        $this->assertStringContainsString('http://localhost:*', $csp);
        $this->assertStringContainsString('http://127.0.0.1:*', $csp);
        $this->assertStringNotContainsString('[::1]', $csp);
        $this->assertStringNotContainsString('fonts.googleapis.com', $csp);
        $this->assertStringNotContainsString('fonts.gstatic.com', $csp);
    }

    public function test_filament_login_response_includes_security_headers(): void
    {
        $response = $this->get(route('filament.admin.auth.login'));

        $response->assertOk();
        $this->assertSecurityHeaders($response);
    }

    public function test_error_response_includes_security_headers(): void
    {
        $response = $this->get('/halaman-yang-tidak-ada');

        $response->assertNotFound();
        $this->assertSecurityHeaders($response);
    }

    public function test_production_error_page_includes_security_headers(): void
    {
        $this->withoutVite();
        $this->app['env'] = 'production';
        config(['app.debug' => false]);

        $response = $this->get('/halaman-yang-tidak-ada');

        $response->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan');
        $this->assertSecurityHeaders($response);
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
