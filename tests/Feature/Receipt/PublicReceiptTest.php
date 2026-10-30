<?php

namespace Tests\Feature\Receipt;

use App\Http\Controllers\ReceiptController;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsAppReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublicReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(array $overrides = []): Order
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Kasir Satu']);
        $menu = Menu::factory()->create(['name' => 'Kopi Susu']);

        $order = Order::factory()->completed()->create(array_merge([
            'cashier_id' => $cashier->id,
            'payment_method' => 'cash',
            'status' => 'completed',
            'customer_name' => 'Budi',
            'total_amount' => 40000,
        ], $overrides));

        OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'unit_price' => 20000,
            'subtotal' => 40000,
        ]);

        return $order;
    }

    public function test_receipt_is_public_and_renders_without_authentication(): void
    {
        Setting::set('cafe_name', 'Kopi Kita');
        Setting::set('cafe_address', 'Jl. Melati 1');
        Setting::set('cafe_phone', '08123456789');

        $order = $this->makeOrder();

        $this->get(route('receipt.show-by-token', ['order' => $order->receipt_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.order_code', $order->order_code)
                ->where('order.status_label', 'Selesai')
                ->where('order.payment_label', 'Tunai')
                ->where('order.items.0.name', 'Kopi Susu')
                ->where('order.total_amount', 40000)
                ->where('cafe.name', 'Kopi Kita')
                ->where('cafe.address', 'Jl. Melati 1')
                ->where('receiptUrl', $order->receipt_url));
    }

    public function test_receipt_token_is_a_uuid_v4_and_resolves_the_order(): void
    {
        $order = $this->makeOrder();

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $order->receipt_token,
        );

        $this->get('/struk-pesanan/'.$order->receipt_token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.receipt_token', $order->receipt_token));
    }

    public function test_unknown_or_malformed_token_returns_not_found(): void
    {
        $this->get('/struk-pesanan/not-a-real-token')->assertNotFound();
    }

    public function test_receipt_link_never_expires(): void
    {
        $order = $this->makeOrder();

        $this->travel(10)->years();

        $this->get($order->receipt_url)->assertOk();
    }

    public function test_noauth_route_replaces_the_dead_order_code_action(): void
    {
        $this->assertFalse(method_exists(ReceiptController::class, 'show'));
    }

    public function test_whatsapp_number_and_receipt_url_are_ready_for_a_client_side_wa_link(): void
    {
        Setting::set('cafe_whatsapp', '0812-3456-7890');
        Setting::set('receipt_whatsapp_template', 'Struk pesanan: (link)');

        $order = $this->makeOrder();

        $this->get($order->receipt_url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cafe.whatsapp_number', '6281234567890')
                ->where('receiptUrl', $order->receipt_url));

        // Halaman publik membangun wa.me di sisi klien dari prop yang sama; ini
        // memastikan kontrak URL-encoding yang diandalkan klien.
        $link = app(WhatsAppReceiptService::class)->buildWaMeLink($order, '08123456789');

        $this->assertStringStartsWith('https://wa.me/628123456789?text=', $link);
        $this->assertStringContainsString(urlencode($order->receipt_url), $link);
    }

    public function test_missing_phone_is_handled_gracefully(): void
    {
        $order = $this->makeOrder();

        $this->get($order->receipt_url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cafe.whatsapp_number', '')
                ->where('receiptUrl', $order->receipt_url));
    }

    public function test_pay_later_receipt_shows_payment_breakdown(): void
    {
        $order = $this->makeOrder([
            'payment_method' => 'pay_later',
            'status' => 'unpaid',
            'total_amount' => 40000,
        ]);

        OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 15000,
            'payment_date' => now(),
            'payment_method' => 'cash',
            'cashier_id' => $order->cashier_id,
        ]);

        $this->get($order->receipt_url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.paid_amount', 15000)
                ->where('order.remaining_amount', 25000)
                ->where('order.payments.0.amount', 15000)
                ->where('order.status_label', 'Belum Lunas'));
    }
}
