<?php

namespace Tests\Feature\Payment;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QrisOptionalFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(UploadQrisProofAction::disk());
    }

    private function cashier(): User
    {
        return User::factory()->create(['role' => 'cashier']);
    }

    private function qrisOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'status' => OrderStatus::Pending->value,
            'order_type' => 'qr',
            'payment_method' => 'qris',
            'payment_proof' => null,
            'qris_status' => null,
        ], $overrides));
    }

    public function test_cashier_can_accept_qris_without_proof_with_an_audit_note(): void
    {
        $order = $this->qrisOrder();
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.accept', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertSame('diterima tanpa bukti', $fresh->qris_note);
    }

    public function test_cashier_can_accept_a_submitted_proof_and_the_file_is_removed(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = $this->qrisOrder([
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.accept', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');
    }

    public function test_submitted_qris_order_is_accepted_into_pending_and_then_processed(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = $this->qrisOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.accept', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertNull($fresh->processed_at);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'processing'])
            ->assertOk();

        $fresh->refresh();
        $this->assertSame(OrderStatus::Processing, $fresh->status);
        $this->assertNotNull($fresh->processed_at);
    }

    public function test_submitted_qris_order_can_be_rejected_without_losing_submitted_state(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = $this->qrisOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);

        $this->actingAs($this->cashier())
            ->postJson(route('kasir.order.qris.reject', $order), ['reason' => 'Bukti buram.'])
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(QrisStatus::Rejected, $fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');
    }

    public function test_cashier_rejection_moves_the_order_to_rejected_and_deletes_the_proof(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = $this->qrisOrder([
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);

        $this->actingAs($this->cashier())
            ->postJson(route('kasir.order.qris.reject', $order), ['reason' => 'Bukti buram.'])
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(QrisStatus::Rejected, $fresh->qris_status);
        $this->assertSame('Bukti buram.', $fresh->rejection_note);
        $this->assertNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');
    }

    public function test_proof_is_served_only_through_a_signed_temporary_url(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $order = $this->qrisOrder([
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
        ]);
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->get(route('kasir.order.qris.proof', $order))
            ->assertForbidden();

        $signedUrl = $order->payment_proof_url;
        $this->assertNotNull($signedUrl);
        $this->assertStringContainsString('signature=', $signedUrl);

        $this->actingAs($cashier)->get($signedUrl)->assertOk();
    }
}
