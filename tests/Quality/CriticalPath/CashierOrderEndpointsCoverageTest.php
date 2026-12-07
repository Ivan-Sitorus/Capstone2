<?php

declare(strict_types=1);

namespace Tests\Quality\CriticalPath;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\ReceivableService;
use App\Services\WhatsAppReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Closes A4/P11-04 gaps in the cashier critical path:
 * `kasir.order.confirm-payment`, `kasir.pending-count`, and the behaviour of
 * `kasir.order.whatsapp-link` (previously only a route-registration gate).
 */
final class CashierOrderEndpointsCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_payment_settles_the_remaining_receivable(): void
    {
        $cashier = $this->cashier();
        $order = $this->receivableOrder();

        $this->actingAs($cashier, 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), ['payment_method' => 'qris'])
            ->assertOk()
            ->assertJsonPath('message', 'Pembayaran dikonfirmasi.');

        $this->assertDatabaseHas('order_payments', [
            'order_id' => $order->id,
            'amount' => 50000,
            'payment_method' => 'qris',
            'cashier_id' => $cashier->id,
        ]);

        $order->refresh();

        self::assertSame(50000, (int) $order->paid_amount);
        self::assertTrue($order->is_paid);
        self::assertSame('completed', $order->status->value);
    }

    public function test_confirm_payment_rejects_a_non_receivable_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'unpaid',
            'payment_method' => 'cash',
            'total_amount' => 50000,
        ]);

        $this->actingAs($this->cashier(), 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), ['payment_method' => 'cash'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Pesanan ini bukan piutang.');

        self::assertSame('cash', $order->fresh()->payment_method->value);
    }

    public function test_confirm_payment_rejects_an_already_settled_receivable(): void
    {
        $cashier = $this->cashier();
        $order = $this->receivableOrder();

        app(ReceivableService::class)->recordPayment($order, [
            'amount' => 50000,
            'payment_method' => 'cash',
        ], $cashier);

        $this->actingAs($cashier, 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), ['payment_method' => 'cash'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Piutang ini sudah lunas.');

        $this->assertDatabaseCount('order_payments', 1);
    }

    public function test_confirm_payment_validates_the_payment_method(): void
    {
        $order = $this->receivableOrder();

        $this->actingAs($this->cashier(), 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');

        $this->actingAs($this->cashier(), 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), ['payment_method' => 'crypto'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');

        $this->assertDatabaseCount('order_payments', 0);
    }

    public function test_pending_count_includes_cashier_and_cash_qris_orders_only(): void
    {
        $cashier = $this->cashier();

        Order::factory()->create(['status' => 'pending', 'order_type' => 'cashier', 'payment_method' => 'cash']);
        Order::factory()->create(['status' => 'pending', 'order_type' => 'qr', 'payment_method' => 'qris']);
        Order::factory()->create(['status' => 'pending', 'order_type' => 'qr', 'payment_method' => 'pay_later']);
        Order::factory()->create(['status' => 'processing', 'order_type' => 'cashier', 'payment_method' => 'cash']);

        $response = $this->actingAs($cashier, 'web')->getJson(route('kasir.pending-count'));

        $response->assertOk()->assertJsonPath('count', 2);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_whatsapp_receipt_service_builds_a_normalized_link_from_the_template(): void
    {
        Setting::set('receipt_whatsapp_template', 'Struk pesanan: (link)');

        $order = Order::factory()->completed()->create(['payment_method' => 'cash']);

        $link = app(WhatsAppReceiptService::class)->buildWaMeLink($order, '0812-3456-7890');

        self::assertSame(
            'https://wa.me/6281234567890?text='.urlencode('Struk pesanan: '.$order->receipt_url),
            $link,
        );
    }

    public function test_whatsapp_receipt_service_rejects_an_invalid_phone(): void
    {
        $order = Order::factory()->completed()->create(['payment_method' => 'cash']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid phone number: 123');

        app(WhatsAppReceiptService::class)->buildWaMeLink($order, '123');
    }

    public function test_whatsapp_link_route_returns_a_link_for_an_authorized_cashier(): void
    {
        Setting::set('receipt_whatsapp_template', 'Struk pesanan: (link)');

        $order = Order::factory()->completed()->create(['payment_method' => 'cash']);

        $response = $this->actingAs($this->cashier(), 'web')
            ->postJson(route('kasir.order.whatsapp-link', $order), ['phone' => '0812-3456-7890']);

        $response->assertOk()->assertJsonStructure(['wa_link']);

        self::assertSame(
            'https://wa.me/6281234567890?text='.urlencode('Struk pesanan: '.$order->receipt_url),
            $response->json('wa_link'),
        );
    }

    public function test_whatsapp_link_route_rejects_an_invalid_phone(): void
    {
        $order = Order::factory()->completed()->create(['payment_method' => 'cash']);

        $this->actingAs($this->cashier(), 'web')
            ->postJson(route('kasir.order.whatsapp-link', $order), ['phone' => '123'])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Invalid phone number: 123']);
    }

    public function test_whatsapp_link_route_is_hidden_when_the_feature_flag_is_off(): void
    {
        config(['features.receipt_whatsapp' => false]);

        $order = Order::factory()->completed()->create(['payment_method' => 'cash']);

        $this->actingAs($this->cashier(), 'web')
            ->postJson(route('kasir.order.whatsapp-link', $order), ['phone' => '081234567890'])
            ->assertNotFound();
    }

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);
    }

    private function receivableOrder(): Order
    {
        return Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
            'cashier_id' => null,
        ]);
    }
}
