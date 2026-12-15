<?php

namespace Tests\Feature\Payment;

use App\Actions\UploadQrisProofAction;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QrisProofUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(UploadQrisProofAction::disk());
        Storage::fake('public');
    }

    private function makeOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => null,
            'status' => 'pending',
            'payment_method' => 'qris',
            'payment_proof' => null,
        ], $overrides));
    }

    private function upload(Order $order)
    {
        return $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->post(route('customer.payment.qris-proof', $order), [
                'proof' => UploadedFile::fake()->image('proof.png'),
            ]);
    }

    public function test_first_upload_marks_the_proof_as_submitted(): void
    {
        $order = $this->makeOrder();

        $this->upload($order)->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        $this->assertNotNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertExists($fresh->payment_proof);
        Storage::disk('public')->assertMissing($fresh->payment_proof);
    }

    public function test_resubmit_upload_increments_the_attempt_counter_and_deletes_the_old_file(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/old.png', 'old');

        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => 1,
            'rejection_note' => 'Bukti kurang jelas.',
            'payment_proof' => 'qris-proofs/old.png',
        ]);

        $this->upload($order)->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame(2, $fresh->qris_resubmit_attempts);
        $this->assertNull($fresh->rejection_note);
        $this->assertNotNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/old.png');
    }

    public function test_resubmit_cap_is_enforced(): void
    {
        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS,
        ]);

        $response = $this->upload($order);

        $response->assertStatus(409);
        $this->assertStringContainsString('Batas pengunggahan ulang', $response->json('message'));

        $fresh = $order->fresh();
        $this->assertNull($fresh->payment_proof);
        $this->assertSame(UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS, $fresh->qris_resubmit_attempts);
        $this->assertSame(QrisStatus::Rejected, $fresh->qris_status);
    }

    public function test_upload_rejects_non_image_files(): void
    {
        $order = $this->makeOrder();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->withHeader('Accept', 'application/json')
            ->post(route('customer.payment.qris-proof', $order), [
                'proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
            ])
            ->assertUnprocessable();

        $this->assertNull($order->fresh()->payment_proof);
    }

    public function test_accepted_qris_order_cannot_upload_and_stays_unchanged(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/existing.png', 'old');

        $order = $this->makeOrder([
            'status' => 'pending',
            'qris_status' => QrisStatus::Accepted->value,
            'payment_proof' => 'qris-proofs/existing.png',
        ]);

        $response = $this->upload($order);

        $response->assertStatus(409);
        $this->assertStringContainsString('sudah diterima', (string) $response->json('message'));

        $fresh = $order->fresh();
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame('qris', $fresh->payment_method->value);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertSame('qris-proofs/existing.png', $fresh->payment_proof);
        $this->assertSame(
            ['qris-proofs/existing.png'],
            Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY),
        );
    }

    public function test_transaction_guard_rejects_an_order_accepted_after_the_request_model_was_bound(): void
    {
        $order = $this->makeOrder();
        $stale = Order::query()->findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update([
            'qris_status' => QrisStatus::Accepted->value,
            'payment_proof' => null,
        ]);

        $response = $this->upload($stale);

        $response->assertStatus(409);
        $this->assertStringContainsString('sudah diterima', (string) $response->json('message'));

        $fresh = $order->fresh();
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame([], Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY));
    }

    public function test_non_qris_order_cannot_upload_proof_and_stays_unchanged(): void
    {
        $order = $this->makeOrder([
            'status' => 'pending',
            'payment_method' => 'cash',
        ]);

        $response = $this->upload($order);

        $response->assertStatus(409);
        $response->assertJson(['message' => 'Status pesanan tidak valid.']);

        $fresh = $order->fresh();
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame('cash', $fresh->payment_method->value);
        $this->assertNull($fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame([], Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY));
    }
}
