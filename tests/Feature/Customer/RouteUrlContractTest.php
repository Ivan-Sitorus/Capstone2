<?php

namespace Tests\Feature\Customer;

use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteUrlContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_route_names_map_to_the_canonical_paths(): void
    {
        $id = PublicId::generate();

        $this->assertSame('/pesanan/'.$id, parse_url(route('order.show', ['order' => $id]), PHP_URL_PATH));
        $this->assertSame(
            '/pelanggan/pesanan/'.$id.'/pembayaran',
            parse_url(route('customer.payment.choose', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/pelanggan/pesanan/'.$id.'/pembayaran/qris',
            parse_url(route('customer.payment.qris', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/api/pesanan/'.$id.'/bayar/tunai',
            parse_url(route('customer.payment.cash', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/api/pesanan/'.$id.'/bayar/qris',
            parse_url(route('customer.payment.qris-init', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/api/pesanan/'.$id.'/bukti-qris',
            parse_url(route('customer.payment.qris-proof', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame('/api/pesanan', parse_url(route('customer.order.store'), PHP_URL_PATH));
        $this->assertSame('/kasir/dasbor', parse_url(route('kasir.dashboard'), PHP_URL_PATH));
        $this->assertSame(
            '/kasir/pesanan/'.$id.'/qris/bukti',
            parse_url(route('kasir.order.qris.proof', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/kasir/pesanan/'.$id.'/qris/terima',
            parse_url(route('kasir.order.qris.accept', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/kasir/pesanan/'.$id.'/qris/tolak',
            parse_url(route('kasir.order.qris.reject', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/kasir/pesanan/'.$id.'/batal',
            parse_url(route('kasir.order.cancel', ['order' => $id]), PHP_URL_PATH),
        );
        $this->assertSame(
            '/kasir/pesanan/'.$id.'/whatsapp-link',
            parse_url(route('kasir.order.whatsapp-link', ['order' => $id]), PHP_URL_PATH),
        );
    }

    public function test_legacy_route_names_and_paths_are_not_registered(): void
    {
        $id = PublicId::generate();

        foreach ([
            'receipt.show-by-token',
            'customer.order.status',
        ] as $legacyName) {
            $this->assertNull(Route::getRoutes()->getByName($legacyName), "Route {$legacyName} harus sudah dihapus.");
        }

        $this->get('/struk-pesanan/'.$id)->assertNotFound();
        $this->get('/pelanggan/pesanan/'.$id.'/status')->assertNotFound();
        $this->get('/pelanggan/pesanan/'.$id.'/payment')->assertNotFound();
        $this->get('/pelanggan/pesanan/'.$id.'/payment/qris')->assertNotFound();
        $this->postJson('/api/pesanan/'.$id.'/pay/cash')->assertNotFound();
        $this->postJson('/api/pesanan/'.$id.'/pay/qris')->assertNotFound();
        $this->postJson('/api/pesanan/'.$id.'/qris-proof')->assertNotFound();
        $this->get('/kasir/dashboard')->assertNotFound();
        $this->get('/kasir/auth-unavailable')->assertNotFound();
        $this->patchJson('/kasir/pesanan/'.$id.'/cancel')->assertNotFound();
        $this->get('/kasir/pesanan/'.$id.'/qris/proof')->assertNotFound();
        $this->postJson('/kasir/pesanan/'.$id.'/qris/accept')->assertNotFound();
        $this->postJson('/kasir/pesanan/'.$id.'/qris/reject')->assertNotFound();
    }
}
