<?php

namespace Tests\Feature\Receipt;

use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsAppReceiptService;
use App\Support\CustomerSession;
use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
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

    public function test_order_page_is_public_and_renders_without_authentication(): void
    {
        Setting::set('cafe_name', 'Kopi Kita');
        Setting::set('cafe_address', 'Jl. Melati 1');
        Setting::set('cafe_phone', '08123456789');

        $order = $this->makeOrder(['phone' => '081200000001']);

        $this->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id)
                ->where('order.order_code', $order->order_code)
                ->where('order.status', 'completed')
                ->where('order.status_label', 'Selesai')
                ->where('order.payment_label', 'Tunai')
                ->where('order.qris_status', null)
                ->where('order.rejection_note', null)
                ->where('order.items.0.name', 'Kopi Susu')
                ->where('order.total_amount', 40000)
                ->where('cafe.name', 'Kopi Kita')
                ->where('cafe.address', 'Jl. Melati 1')
                ->where('isOwner', false)
                ->where('receiptUrl', $order->receipt_url)
                ->where('qrisProofEnabled', true)
                ->where('whatsappShareEnabled', true)
                ->missing('order.phone')
                ->missing('order.receipt_token')
                ->missing('cafe.receipt_footer'));
    }

    public function test_public_id_is_a_uuid_v4_and_resolves_the_order(): void
    {
        $order = $this->makeOrder();

        $this->assertSame(PublicId::LENGTH, strlen($order->public_id));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $order->public_id,
        );
        $this->assertTrue(PublicId::isValid($order->public_id));
        $this->assertSame(url('/pesanan/'.$order->public_id), $order->receipt_url);

        $this->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.public_id', $order->public_id)
                ->missing('order.receipt_token'));
    }

    public function test_unified_page_exposes_qris_status_and_rejection_note(): void
    {
        $order = $this->makeOrder([
            'status' => 'submitted',
            'payment_method' => 'qris',
            'qris_status' => 'rejected',
            'rejection_note' => 'Bukti kurang jelas.',
        ]);

        $this->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.status', 'submitted')
                ->where('order.payment_method', 'qris')
                ->where('order.qris_status', 'rejected')
                ->where('order.rejection_note', 'Bukti kurang jelas.')
                ->where('isOwner', false));
    }

    public function test_owner_flag_is_true_only_for_the_session_owning_the_order(): void
    {
        $order = $this->makeOrder(['phone' => '081200000001']);

        $this->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('isOwner', false)
                ->where('order.public_id', $order->public_id));

        $this->flushSession();

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('isOwner', true)
                ->where('order.public_id', $order->public_id));

        $this->flushSession();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isOwner', true));

        $this->flushSession();

        $this->withSession([CustomerSession::PHONE_KEY => '089900000009'])
            ->get('/pesanan/'.$order->public_id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isOwner', false));
    }

    public function test_draft_order_redirects_its_owner_to_payment_choose(): void
    {
        $order = $this->makeOrder([
            'status' => 'draft',
            'payment_method' => null,
            'phone' => null,
        ]);

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->get('/pesanan/'.$order->public_id)
            ->assertRedirect(route('customer.payment.choose', ['order' => $order->public_id]));
    }

    public function test_draft_order_is_not_found_for_public_viewers(): void
    {
        $order = $this->makeOrder([
            'status' => 'draft',
            'payment_method' => null,
            'phone' => null,
        ]);

        $this->get('/pesanan/'.$order->public_id)->assertNotFound();

        $this->flushSession();

        $this->withSession([CustomerSession::PHONE_KEY => '089900000009'])
            ->get('/pesanan/'.$order->public_id)
            ->assertNotFound();
    }

    public function test_unknown_or_malformed_public_id_returns_not_found(): void
    {
        $this->get('/pesanan/not-a-real-token')->assertNotFound();
        $this->get('/pesanan/'.PublicId::generate())->assertNotFound();
        $this->get('/pesanan/1')->assertNotFound();
    }

    public function test_legacy_receipt_and_status_routes_are_removed(): void
    {
        $order = $this->makeOrder();

        $this->assertNull(Route::getRoutes()->getByName('receipt.show-by-token'));
        $this->assertNull(Route::getRoutes()->getByName('customer.order.status'));

        $this->get('/struk-pesanan/'.$order->public_id)->assertNotFound();
        $this->get('/pelanggan/pesanan/'.$order->public_id.'/status')->assertNotFound();
    }

    public function test_receipt_link_never_expires(): void
    {
        $order = $this->makeOrder();

        $this->travel(10)->years();

        $this->get($order->receipt_url)->assertOk();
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
                ->where('order.payments.0.payment_method', 'cash')
                ->where('order.status_label', 'Belum Lunas'));
    }
}
