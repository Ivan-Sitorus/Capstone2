<?php

namespace Tests\Feature\Profile;

use App\Models\Order;
use App\Profiles\ProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptWhatsAppGateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Route struk publik dikendalikan capability `receipt`, bukan feature
     * `receipt_whatsapp`: mematikan share WhatsApp tidak boleh mematikan struk
     * digital.
     */
    #[DataProvider('serverProfiles')]
    public function test_public_receipt_stays_available_when_whatsapp_flag_is_disabled(string $profile): void
    {
        $this->useProfile($profile);
        config(['features.receipt_whatsapp' => false]);

        $order = Order::factory()->completed()->create();

        $this->get('/struk-pesanan/'.$order->receipt_token)
            ->assertOk();
    }

    public function test_receipt_route_uses_receipt_capability_without_whatsapp_feature(): void
    {
        $route = Route::getRoutes()->getByName('receipt.show-by-token');

        $this->assertNotNull($route);

        $middleware = $route->gatherMiddleware();

        $this->assertContains('profile.capability:receipt', $middleware);
        $this->assertNotContains('feature:receipt_whatsapp', $middleware);
    }

    public function test_cashier_whatsapp_link_still_follows_the_whatsapp_flag(): void
    {
        $route = Route::getRoutes()->getByName('kasir.order.whatsapp-link');

        $this->assertNotNull($route);
        $this->assertContains('feature:receipt_whatsapp', $route->gatherMiddleware());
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

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
