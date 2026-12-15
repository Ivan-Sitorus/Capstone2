<?php

namespace Tests\Feature\Storage;

use App\Actions\UploadQrisProofAction;
use App\Enums\QrisStatus;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * File-side rules for QRIS proof uploads: private disk, replacement cleanup,
 * and the resubmit cap re-checked against the transaction row.
 */
class QrisProofStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(UploadQrisProofAction::disk());
        Storage::fake('public');
    }

    private function upload(Order $order): JsonResponse
    {
        $request = Request::create(
            route('customer.payment.qris-proof', $order, false),
            'POST',
            [],
            [],
            ['proof' => UploadedFile::fake()->image('proof.png')],
            ['HTTP_ACCEPT' => 'application/json'],
        );

        return app(UploadQrisProofAction::class)->handle($request, $order);
    }

    private function makeOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => null,
            'status' => 'pending',
            'payment_method' => 'qris',
            'payment_proof' => null,
            'qris_status' => null,
            'qris_resubmit_attempts' => 0,
        ], $overrides));
    }

    public function test_resubmit_cap_is_rechecked_against_the_transaction_row(): void
    {
        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS - 1,
        ]);

        // The controller bound this model before another resubmit committed.
        $stale = Order::query()->findOrFail($order->id);

        Order::query()->whereKey($order->id)->update([
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'qris_resubmit_attempts' => UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS,
        ]);

        $response = $this->upload($stale);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString(
            'Batas pengunggahan ulang',
            (string) $response->getData(true)['message'],
        );

        $fresh = $order->fresh();
        $this->assertSame(UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS, $fresh->qris_resubmit_attempts);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertNull($fresh->payment_proof);

        // The rejected upload must not leave an orphan proof behind.
        $this->assertSame([], Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY));
    }

    public function test_successful_resubmit_replaces_the_old_private_file_after_commit(): void
    {
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/old.png', 'old');

        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => 1,
            'rejection_note' => 'Bukti kurang jelas.',
            'payment_proof' => 'qris-proofs/old.png',
        ]);

        $response = $this->upload($order);

        $this->assertSame(200, $response->getStatusCode());

        $fresh = $order->fresh();
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame(2, $fresh->qris_resubmit_attempts);
        $this->assertNull($fresh->rejection_note);
        $this->assertNotSame('qris-proofs/old.png', $fresh->payment_proof);

        $disk = Storage::disk(UploadQrisProofAction::disk());
        $disk->assertMissing('qris-proofs/old.png');
        $disk->assertExists($fresh->payment_proof);
        $this->assertSame([$fresh->payment_proof], $disk->files(UploadQrisProofAction::DIRECTORY));

        // The proof stays on the private disk and is never exposed publicly.
        Storage::disk('public')->assertMissing($fresh->payment_proof);
    }
}
