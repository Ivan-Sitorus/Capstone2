<?php

namespace Tests\Feature\Customer;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CustomerApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_state_changing_customer_routes_enable_throttle_and_origin_check(): void
    {
        foreach ([
            'customer.order.store',
            'customer.payment.cash',
            'customer.payment.qris-init',
            'customer.payment.qris-proof',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route {$name} tidak ditemukan.");
            $middleware = $route->gatherMiddleware();

            $this->assertContains('throttle:customer-api', $middleware, "{$name} tanpa throttle.");
            $this->assertContains('customer.origin', $middleware, "{$name} tanpa cek origin.");
        }
    }

    public function test_foreign_origin_is_rejected(): void
    {
        $this->withHeader('Origin', 'https://evil.test')
            ->postJson(route('customer.order.store'), [])
            ->assertForbidden();
    }

    public function test_foreign_referer_is_rejected_when_origin_is_missing(): void
    {
        $this->withHeader('Referer', 'https://evil.test/pelanggan/keranjang')
            ->postJson(route('customer.order.store'), [])
            ->assertForbidden();
    }

    public function test_same_origin_request_passes_the_origin_check(): void
    {
        // Origin cocok; permintaan lanjut ke validasi sehingga gagal 422, bukan 403.
        $this->withHeader('Origin', 'http://localhost')
            ->postJson(route('customer.order.store'), [])
            ->assertStatus(422);
    }

    public function test_non_browser_request_without_origin_or_referer_is_allowed(): void
    {
        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(422);
    }
}
