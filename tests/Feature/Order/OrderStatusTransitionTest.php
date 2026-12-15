<?php

namespace Tests\Feature\Order;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Http\Controllers\Cashier\CashierOrderController;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'status' => 'pending',
            'payment_method' => 'cash',
            'total_amount' => 20000,
        ], $overrides));
    }

    /**
     * Simulate the lost update: this cashier read `pending`, but another
     * cashier already moved the row to `processing` before the conditional
     * update runs.
     */
    public function test_second_cashier_cannot_process_an_already_processed_order(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder();
        $stale = Order::findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update(['status' => 'processing']);

        $request = Request::create('/kasir/pesanan/'.$order->id.'/status', 'PATCH', [
            'status' => 'processing',
        ]);

        $response = app(CashierOrderController::class)
            ->updateStatus($request, $stale, app(InventoryService::class));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            'Pesanan sudah diproses oleh kasir lain.',
            $response->getData(true)['message']
        );
        $this->assertSame('processing', $order->fresh()->status->value);
    }

    public function test_cancel_is_rejected_when_the_order_was_processed_in_the_meantime(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder();
        $stale = Order::findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update(['status' => 'processing']);

        $request = Request::create('/kasir/pesanan/'.$order->id.'/cancel', 'PATCH', [
            'reason' => 'Salah pesan',
        ]);

        $response = app(CashierOrderController::class)->cancel($request, $stale);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            'Pesanan sudah diproses oleh kasir lain.',
            $response->getData(true)['message']
        );
        $this->assertSame('processing', $order->fresh()->status->value);
    }

    public function test_confirm_cash_cannot_process_an_order_twice(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier);

        $order = $this->makeOrder(['payment_method' => 'cash']);
        $stale = Order::findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update(['status' => 'processing']);

        try {
            app(OrderProcessingService::class)->processOrder($stale, PaymentMethod::Cash);
            $this->fail('Pesanan yang sudah diproses seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Pesanan sudah diproses oleh kasir lain.', $e->getMessage());
        }

        $this->assertSame('processing', $order->fresh()->status->value);
    }

    public function test_processing_transition_succeeds_when_no_one_raced(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder();

        $this->actingAs($cashier)
            ->patch(route('kasir.order.update-status', $order), ['status' => 'processing'])
            ->assertOk()
            ->assertJson(['message' => 'Status diperbarui.']);

        $this->assertSame('processing', $order->fresh()->status->value);
    }

    public function test_generic_processing_transition_rejects_a_pending_qris_order(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        // 422, bukan 409: state pesanan valid (pending), tetapi endpoint
        // generik ini hanya untuk tunai. Exception yang dipakai adalah
        // paymentMethodMismatch yang sudah menjadi kontrak 422.
        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'processing'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Metode pembayaran tidak sesuai.']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/proof.png', $fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/proof.png');
    }

    public function test_generic_pending_transition_rejects_submitted_qris_orders(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
            'cashier_id' => null,
        ]);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertStatus(409)
            ->assertJson(['message' => 'Pesanan QRIS harus diterima melalui konfirmasi QRIS.']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/proof.png', $fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/proof.png');
    }

    public function test_generic_pending_transition_accepts_submitted_cash_orders(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Cash->value,
            'cashier_id' => null,
        ]);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame($cashier->id, $fresh->cashier_id);
    }

    public function test_pending_order_cannot_jump_directly_to_completed(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder();

        $this->actingAs($cashier)
            ->patch(route('kasir.order.update-status', $order), ['status' => 'completed'])
            ->assertStatus(409)
            ->assertJson(['message' => 'Transisi status tidak valid.']);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_unsupported_status_value_is_rejected_as_validation_error(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder();

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'cancelled'])
            ->assertStatus(422);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_completed_order_cannot_be_cancelled_over_http(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder(['status' => OrderStatus::Completed->value]);

        $this->actingAs($cashier)
            ->patch(route('kasir.order.cancel', $order), ['reason' => 'Terlambat'])
            ->assertStatus(409)
            ->assertJson(['message' => 'Pesanan ini tidak dapat dibatalkan.']);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_unpaid_pay_later_order_cannot_be_completed_over_http(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        $this->actingAs($cashier)
            ->patch(route('kasir.order.update-status', $order), ['status' => 'completed'])
            ->assertStatus(409)
            ->assertJson(['message' => 'Pesanan belum lunas. Konfirmasi pembayaran terlebih dahulu.']);

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
    }

    public function test_pay_later_with_payment_cannot_be_cancelled_over_http(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 10000,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_date' => now(),
            'cashier_id' => $cashier->id,
        ]);

        $this->actingAs($cashier)
            ->patch(route('kasir.order.cancel', $order), ['reason' => 'Batal'])
            ->assertStatus(409)
            ->assertJson([
                'message' => 'Piutang ini sudah memiliki pembayaran. Hubungi admin untuk membatalkan pembayaran.',
            ]);

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
    }

    public function test_confirm_cash_with_a_non_cash_order_is_unprocessable(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder(['payment_method' => PaymentMethod::Qris->value]);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.confirm-cash', $order))
            ->assertStatus(422)
            ->assertJson(['message' => 'Metode pembayaran tidak sesuai.']);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_qris_reject_requires_a_reason(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.reject', $order), [])
            ->assertStatus(422);

        $this->assertSame(QrisStatus::ProofSubmitted, $order->fresh()->qris_status);
    }

    public function test_qris_accept_rejects_an_order_whose_proof_is_not_in_review(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::Rejected->value,
        ]);

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.accept', $order))
            ->assertStatus(409)
            ->assertJson(['message' => 'Bukti QRIS tidak dalam status review.']);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }
}
