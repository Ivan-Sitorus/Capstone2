<?php

namespace Tests\Feature\Storage;

use App\Actions\UploadQrisProofAction;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Support\StorageUrl;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Storage\Support\RecordsStorageIo;
use Tests\TestCase;

/**
 * P4-03: QRIS proof uploads must follow the profile-aware logical `private`
 * disk, issue short-lived signed URLs, enforce the three-resubmit cap, and
 * keep every filesystem operation outside the database transaction.
 */
class QrisProofLogicalDiskTest extends TestCase
{
    use RecordsStorageIo, RefreshDatabase;

    private function upload(Order $order): JsonResponse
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

    public function test_uploads_follow_the_private_logical_disk_for_every_profile(): void
    {
        foreach (['vps', 'android', 'vercel'] as $profile) {
            config(['profiles.active' => $profile]);

            $physicalDisk = StorageUrl::disk(StorageUrl::PRIVATE);

            Storage::fake($physicalDisk);
            Storage::fake('local');
            Storage::fake('public');

            $order = $this->makeOrder();
            $response = $this->upload($order);

            $this->assertSame(200, $response->getStatusCode(), $profile);

            $fresh = $order->fresh();
            $path = (string) $fresh->payment_proof;

            $this->assertStringStartsWith(UploadQrisProofAction::DIRECTORY.'/', $path, $profile);
            Storage::disk($physicalDisk)->assertExists($path);
            Storage::disk('local')->assertMissing($path);
            Storage::disk('public')->assertMissing($path);

            $proofUrl = $response->getData(true)['proof_url'] ?? null;

            $this->assertIsString($proofUrl, $profile);
            $this->assertStringContainsString($path, $proofUrl, $profile);
            $this->assertStringNotContainsString('/storage/'.$path, (string) $proofUrl, $profile);
        }
    }

    public function test_three_resubmits_are_allowed_and_each_old_proof_is_removed(): void
    {
        config(['profiles.active' => 'vps']);

        Storage::fake(StorageUrl::disk(StorageUrl::PRIVATE));

        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => 0,
            'rejection_note' => 'Bukti kurang jelas.',
        ]);

        $disk = Storage::disk(StorageUrl::disk(StorageUrl::PRIVATE));
        $previousPath = null;

        for ($attempt = 1; $attempt <= UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS; $attempt++) {
            $response = $this->upload($order->fresh());

            $this->assertSame(200, $response->getStatusCode(), 'resubmit '.$attempt);

            $fresh = $order->fresh();

            $this->assertSame($attempt, $fresh->qris_resubmit_attempts);
            $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
            $this->assertNotSame($previousPath, $fresh->payment_proof);

            if ($previousPath !== null) {
                $disk->assertMissing($previousPath);
            }

            $disk->assertExists((string) $fresh->payment_proof);
            $previousPath = (string) $fresh->payment_proof;

            if ($attempt < UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS) {
                $order->update(['qris_status' => QrisStatus::Rejected->value]);
            }
        }

        $capped = $this->upload($order->fresh());

        $this->assertSame(409, $capped->getStatusCode());
        $this->assertStringContainsString('Batas pengunggahan ulang', (string) $capped->getData(true)['message']);
        $this->assertSame($previousPath, $order->fresh()->payment_proof);
        $this->assertSame([$previousPath], $disk->files(UploadQrisProofAction::DIRECTORY));
    }

    public function test_old_proof_is_deleted_only_after_the_database_transaction_commits(): void
    {
        config(['profiles.active' => 'vps']);

        Storage::fake(StorageUrl::disk(StorageUrl::PRIVATE));

        $oldPath = 'qris-proofs/old.png';
        $disk = Storage::disk(StorageUrl::disk(StorageUrl::PRIVATE));
        $disk->put($oldPath, 'old');

        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => 1,
            'payment_proof' => $oldPath,
        ]);

        $oldProofExistedAtCommit = false;

        Event::listen(TransactionCommitted::class, function () use ($disk, $oldPath, &$oldProofExistedAtCommit): void {
            $oldProofExistedAtCommit = $disk->exists($oldPath);
        });

        $response = $this->upload($order);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($oldProofExistedAtCommit, 'Berkas lama tidak boleh dihapus sebelum commit.');
        $disk->assertMissing($oldPath);
        $disk->assertExists((string) $order->fresh()->payment_proof);
    }

    public function test_file_io_happens_outside_the_upload_database_transaction(): void
    {
        config(['profiles.active' => 'vps']);

        $spy = $this->recordingDisk(StorageUrl::disk(StorageUrl::PRIVATE));

        $spy->put('qris-proofs/old.png', 'old');
        $spy->operations = [];

        $order = $this->makeOrder([
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => 1,
            'payment_proof' => 'qris-proofs/old.png',
        ]);

        $baselineTransactionLevel = DB::transactionLevel();
        $response = $this->upload($order);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame([], $spy->operations);

        foreach ($spy->operations as $operation) {
            $this->assertSame(
                $baselineTransactionLevel,
                $operation['level'],
                $operation['operation'].' berjalan di dalam transaksi upload.',
            );
        }

        $this->assertContains('put', array_column($spy->operations, 'operation'));
        $this->assertContains('delete', array_column($spy->operations, 'operation'));
    }
}
