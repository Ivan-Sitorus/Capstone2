<?php

namespace Tests\Feature\Payment;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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

    /**
     * Kirim langsung ke action dengan model yang sudah di-bind lebih dulu,
     * sehingga jalur precheck memakai model lama dan guard transaksi diuji
     * terhadap baris terbaru di database.
     */
    private function uploadWithBoundModel(Order $order)
    {
        $request = Request::create(
            '/api/pesanan/'.$order->public_id.'/bukti-qris',
            'POST',
            [],
            [],
            ['proof' => UploadedFile::fake()->image('proof.png')],
            ['HTTP_ACCEPT' => 'application/json'],
        );

        return app(UploadQrisProofAction::class)->handle($request, $order);
    }

    public function test_draft_upload_confirms_order_as_qris_and_resets_the_acceptance_ttl(): void
    {
        $oldUpdatedAt = now()->subHours(2);

        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
            'qris_status' => null,
            'rejection_note' => 'catatan lama',
            'qris_note' => 'catatan lama',
            'qris_resubmit_attempts' => 0,
        ]);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => $oldUpdatedAt->toDateTimeString(),
        ]);

        $response = $this->upload($order);

        $response->assertOk()
            ->assertJsonPath('message', 'Bukti berhasil dikirim')
            ->assertJsonPath('order_code', $order->order_code);
        $this->assertNotNull($response->json('proof_url'));

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertNotNull($fresh->payment_proof);
        $this->assertNull($fresh->rejection_note);
        $this->assertNull($fresh->qris_note);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        $this->assertTrue(
            $fresh->updated_at->greaterThan($oldUpdatedAt),
            'Commit point Draft -> Submitted harus memulai ulang TTL penerimaan kasir.',
        );
        $this->assertTrue($fresh->updated_at->greaterThanOrEqualTo(now()->subMinute()));

        Storage::disk(UploadQrisProofAction::disk())->assertExists($fresh->payment_proof);
        Storage::disk('public')->assertMissing($fresh->payment_proof);
    }

    public function test_draft_upload_conflicts_when_order_was_submitted_with_cash_before_transaction(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
            'qris_status' => null,
        ]);
        $stale = Order::query()->findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Cash->value,
        ]);

        $response = $this->uploadWithBoundModel($stale);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Status pesanan sudah berubah.', $response->getData(true)['message']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Cash, $fresh->payment_method);
        $this->assertNull($fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        $this->assertSame([], Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY));
    }

    public function test_draft_upload_conflicts_when_order_was_accepted_before_transaction(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
            'qris_status' => null,
        ]);
        $stale = Order::query()->findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::Accepted->value,
        ]);

        $response = $this->uploadWithBoundModel($stale);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('sudah diterima', (string) $response->getData(true)['message']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertSame(QrisStatus::Accepted, $fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        $this->assertSame([], Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY));
    }

    public function test_stale_draft_upload_conflicts_after_a_concurrent_qris_commit_and_keeps_the_winner_proof(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
            'qris_status' => null,
        ]);
        $stale = Order::query()->findOrFail($order->id);

        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/winner.png', 'winner');

        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/winner.png',
        ]);

        $response = $this->uploadWithBoundModel($stale);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Status pesanan sudah berubah.', $response->getData(true)['message']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/winner.png', $fresh->payment_proof);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        $this->assertSame(
            ['qris-proofs/winner.png'],
            Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY),
        );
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

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => now()->subHours(2)->toDateTimeString(),
        ]);

        $updatedAtBefore = (string) DB::table('orders')
            ->where('id', $order->id)
            ->value('updated_at');

        $this->upload($order)->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame(2, $fresh->qris_resubmit_attempts);
        $this->assertNull($fresh->rejection_note);
        $this->assertNotNull($fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/old.png');

        $updatedAtAfter = (string) DB::table('orders')
            ->where('id', $order->id)
            ->value('updated_at');

        $this->assertSame(
            $updatedAtBefore,
            $updatedAtAfter,
            'Unggah ulang Submitted/Pending harus mempertahankan updated_at/TTL penerimaan kasir.',
        );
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
