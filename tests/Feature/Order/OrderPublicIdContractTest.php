<?php

namespace Tests\Feature\Order;

use App\Actions\UploadQrisProofAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Kontrak public-ID untuk URL pesanan: route binding memakai `public_id`,
 * sedangkan payload tetap menyertakan `id` numerik untuk key/join internal.
 */
class OrderPublicIdContractTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    private function menu(): Menu
    {
        $category = Category::create(['name' => 'Kopi']);

        return Menu::create([
            'category_id' => $category->id,
            'name' => 'Espresso',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    public function test_cashier_order_detail_payload_exposes_public_id_and_numeric_id(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'pending',
            'payment_method' => 'cash',
        ]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Order/Show')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id));

        // ID auto-increment tidak boleh menjadi route key.
        $this->get(route('kasir.order.show', ['order' => $order->id]))
            ->assertNotFound();
    }

    public function test_cashier_list_payloads_expose_public_id_for_every_order_link(): void
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier, 'web');

        $active = Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'pending',
            'payment_method' => 'cash',
        ]);

        $history = Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'completed',
            'payment_method' => 'cash',
        ]);

        $receivable = Order::factory()->payLater()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $this->get(route('kasir.active-orders', ['search' => $active->order_code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->where('orders.data.0.id', $active->id)
                ->where('orders.data.0.public_id', $active->public_id));

        $this->get(route('kasir.order-history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/OrderHistory')
                ->where('orders.data.0.id', $history->id)
                ->where('orders.data.0.public_id', $history->public_id));

        $this->get(route('kasir.receivables.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Receivables/Index')
                ->where('orders.data.0.id', $receivable->id)
                ->where('orders.data.0.public_id', $receivable->public_id));
    }

    public function test_receivable_payment_route_accepts_public_id_and_rejects_numeric_id(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->payLater()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $payload = ['amount' => 10000, 'payment_method' => 'cash'];

        $this->actingAs($cashier, 'web')
            ->postJson(route('kasir.receivables.pay', ['order' => $order->public_id]), $payload)
            ->assertOk()
            ->assertJsonPath('paid_amount', 10000);

        $this->postJson(route('kasir.receivables.pay', ['order' => $order->id]), $payload)
            ->assertNotFound();
    }

    public function test_customer_payment_pages_payloads_expose_public_id(): void
    {
        $draft = Order::factory()->create([
            'order_type' => 'qr',
            'status' => 'draft',
            'payment_method' => null,
            'payment_proof' => null,
            'qris_status' => null,
        ]);

        $order = Order::factory()->create([
            'order_type' => 'qr',
            'status' => 'pending',
            'payment_method' => 'qris',
            'payment_proof' => null,
            'qris_status' => null,
        ]);

        $this->withSession([CustomerSession::ORDERS_KEY => [
            (string) $draft->id,
            (string) $order->id,
        ]]);

        $this->get(route('customer.payment.choose', ['order' => $draft->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.id', $draft->id)
                ->where('order.public_id', $draft->public_id)
                ->where('qrisProofEnabled', true));

        $this->get(route('customer.payment.qris', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id)
                ->where('order.status', 'pending'));

        $this->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id)
                ->where('order.qris_status', null)
                ->where('order.rejection_note', null)
                ->where('order.table_number', null)
                ->where('isOwner', true)
                ->where('qrisProofEnabled', true)
                ->where('whatsappShareEnabled', true)
                ->missing('order.phone')
                ->missing('order.receipt_token')
                ->has('order.items', 0));

        $this->get(route('customer.payment.choose', ['order' => $draft->id]))
            ->assertNotFound();
        $this->get(route('customer.payment.qris', ['order' => $order->id]))
            ->assertNotFound();
        $this->get(route('order.show', ['order' => $order->id]))
            ->assertNotFound();
    }

    public function test_post_checkout_payload_returns_route_safe_public_id_and_payment_page_resolves(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        $menu = $this->menu();

        $response = $this->postJson(route('customer.order.store'), [
            'customer_name' => 'Budi',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ]);

        $response->assertCreated();

        $order = Order::query()->firstOrFail();

        $response
            ->assertJsonPath('id', $order->id)
            ->assertJsonPath('public_id', $order->public_id)
            // Alias lama yang dipakai halaman keranjang untuk redirect harus
            // route-safe, bukan primary key numerik.
            ->assertJsonPath('order_id', $order->public_id);

        $paymentUrl = route('customer.payment.choose', [
            'order' => $response->json('public_id'),
        ]);

        $this->get($paymentUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.public_id', $order->public_id)
                ->where('qrisProofEnabled', true));

        $this->get(route('customer.payment.choose', ['order' => $order->id]))
            ->assertNotFound();
    }

    public function test_signed_qris_proof_url_uses_public_id_and_numeric_route_is_404(): void
    {
        Storage::fake(UploadQrisProofAction::disk());

        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = Order::factory()->create([
            'order_type' => 'qr',
            'status' => 'pending',
            'payment_method' => 'qris',
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => 'proof_submitted',
        ]);

        $cashier = $this->cashier();

        $signedUrl = $order->payment_proof_url;

        $this->assertNotNull($signedUrl);
        $this->assertStringContainsString(
            '/kasir/pesanan/'.$order->public_id.'/qris/bukti',
            $signedUrl,
        );
        $this->assertStringNotContainsString(
            '/kasir/pesanan/'.$order->id.'/qris/bukti',
            $signedUrl,
        );

        $this->actingAs($cashier, 'web')->get($signedUrl)->assertOk();

        $numericSignedUrl = URL::temporarySignedRoute(
            'kasir.order.qris.proof',
            now()->addMinutes(5),
            ['order' => $order->id],
            absolute: false,
        );

        $this->get($numericSignedUrl)->assertNotFound();
    }
}
