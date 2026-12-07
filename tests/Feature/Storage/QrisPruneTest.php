<?php

namespace Tests\Feature\Storage;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Support\StorageUrl;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Storage\Support\RecordsStorageIo;
use Tests\TestCase;

/**
 * P4-11: `qris:prune` removes private QRIS proof files after 90 days while
 * retaining orders and payment records. The command must follow the
 * profile-aware logical `private` disk, support dry-run and batching, and be
 * idempotent. Tests use fake disks and the in-memory SQLite test database.
 */
class QrisPruneTest extends TestCase
{
    use RecordsStorageIo, RefreshDatabase;

    private const NOW = '2026-12-07 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::NOW);
        config(['profiles.active' => 'vps']);

        Storage::fake(StorageUrl::disk(StorageUrl::PRIVATE));
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function proofDisk(): FilesystemAdapter
    {
        return Storage::disk(StorageUrl::disk(StorageUrl::PRIVATE));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProofOrder(?string $path, array $overrides = []): Order
    {
        if ($path !== null) {
            $this->proofDisk()->put($path, 'proof');
        }

        return Order::factory()->create(array_merge([
            'phone' => null,
            'status' => OrderStatus::Completed->value,
            'payment_method' => 'qris',
            'payment_proof' => $path,
            'completed_at' => Carbon::now()->subDays(120),
            'cancelled_at' => null,
        ], $overrides));
    }

    private function addPayment(Order $order): OrderPayment
    {
        return OrderPayment::create([
            'order_id' => $order->id,
            'amount' => (int) $order->total_amount,
            'payment_date' => $order->completed_at ?? Carbon::now(),
            'payment_method' => 'qris',
            'cashier_id' => null,
        ]);
    }

    public function test_old_completed_proof_is_deleted_while_order_and_payment_records_are_retained(): void
    {
        $oldPath = 'qris-proofs/old-completed.png';
        $recentPath = 'qris-proofs/recent-completed.png';

        $old = $this->makeProofOrder($oldPath, [
            'completed_at' => Carbon::now()->subDays(120),
        ]);
        $recent = $this->makeProofOrder($recentPath, [
            'completed_at' => Carbon::now()->subDays(10),
        ]);
        $payment = $this->addPayment($old);

        $this->artisan('qris:prune')
            ->expectsOutputToContain('Deleted 1 QRIS proof file(s)')
            ->assertExitCode(0);

        $this->proofDisk()->assertMissing($oldPath);
        $this->proofDisk()->assertExists($recentPath);

        $this->assertDatabaseHas('orders', [
            'id' => $old->id,
            'payment_proof' => null,
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $recent->id,
            'payment_proof' => $recentPath,
        ]);
        $this->assertDatabaseHas('order_payments', [
            'id' => $payment->id,
            'order_id' => $old->id,
            'amount' => $payment->amount,
        ]);
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('order_payments', 1);
    }

    public function test_only_completed_and_cancelled_orders_with_terminal_timestamp_are_pruned(): void
    {
        $cancelledPath = 'qris-proofs/old-cancelled.png';
        $pendingPath = 'qris-proofs/old-pending.png';
        $processingPath = 'qris-proofs/old-processing.png';
        $missingTimestampPath = 'qris-proofs/completed-without-timestamp.png';

        $cancelled = $this->makeProofOrder($cancelledPath, [
            'status' => OrderStatus::Cancelled->value,
            'completed_at' => null,
            'cancelled_at' => Carbon::now()->subDays(120),
        ]);
        $pending = $this->makeProofOrder($pendingPath, [
            'status' => OrderStatus::Pending->value,
            'completed_at' => null,
            'cancelled_at' => null,
        ]);
        $processing = $this->makeProofOrder($processingPath, [
            'status' => OrderStatus::Processing->value,
            'completed_at' => null,
            'cancelled_at' => null,
        ]);
        $missingTimestamp = $this->makeProofOrder($missingTimestampPath, [
            'status' => OrderStatus::Completed->value,
            'completed_at' => null,
            'cancelled_at' => null,
        ]);

        $this->artisan('qris:prune')
            ->expectsOutputToContain('Deleted 1 QRIS proof file(s)')
            ->assertExitCode(0);

        $this->proofDisk()->assertMissing($cancelledPath);
        $this->proofDisk()->assertExists($pendingPath);
        $this->proofDisk()->assertExists($processingPath);
        $this->proofDisk()->assertExists($missingTimestampPath);

        $this->assertSame(null, $cancelled->fresh()->payment_proof);
        $this->assertSame($pendingPath, $pending->fresh()->payment_proof);
        $this->assertSame($processingPath, $processing->fresh()->payment_proof);
        $this->assertSame($missingTimestampPath, $missingTimestamp->fresh()->payment_proof);
    }

    public function test_dry_run_reports_count_without_deleting_files_or_updating_records(): void
    {
        $oldPath = 'qris-proofs/dry-run-old.png';
        $recentPath = 'qris-proofs/dry-run-recent.png';

        $old = $this->makeProofOrder($oldPath, [
            'completed_at' => Carbon::now()->subDays(120),
        ]);
        $recent = $this->makeProofOrder($recentPath, [
            'completed_at' => Carbon::now()->subDays(10),
        ]);

        $this->artisan('qris:prune', ['--dry-run' => true])
            ->expectsOutputToContain('Would delete 1 QRIS proof file(s)')
            ->assertExitCode(0);

        $this->proofDisk()->assertExists($oldPath);
        $this->proofDisk()->assertExists($recentPath);

        $this->assertSame($oldPath, $old->fresh()->payment_proof);
        $this->assertSame($recentPath, $recent->fresh()->payment_proof);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_retention_days_and_batch_options_are_honored(): void
    {
        $olderPath = 'qris-proofs/forty-days.png';
        $newerPath = 'qris-proofs/twenty-days.png';

        $older = $this->makeProofOrder($olderPath, [
            'completed_at' => Carbon::now()->subDays(40),
        ]);
        $newer = $this->makeProofOrder($newerPath, [
            'completed_at' => Carbon::now()->subDays(20),
        ]);

        $this->artisan('qris:prune', ['--days' => 30, '--batch' => 1])
            ->expectsOutputToContain('Deleted 1 QRIS proof file(s) older than 30 day(s) on logical disk [private -> private], batch 1.')
            ->assertExitCode(0);

        $this->proofDisk()->assertMissing($olderPath);
        $this->proofDisk()->assertExists($newerPath);
        $this->assertNull($older->fresh()->payment_proof);
        $this->assertSame($newerPath, $newer->fresh()->payment_proof);
    }

    public function test_prune_is_idempotent(): void
    {
        $path = 'qris-proofs/idempotent.png';
        $order = $this->makeProofOrder($path);
        $payment = $this->addPayment($order);

        $this->artisan('qris:prune')
            ->expectsOutputToContain('Deleted 1 QRIS proof file(s)')
            ->assertExitCode(0);

        $this->artisan('qris:prune')
            ->expectsOutputToContain('Deleted 0 QRIS proof file(s)')
            ->assertExitCode(0);

        $this->proofDisk()->assertMissing($path);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_proof' => null,
        ]);
        $this->assertDatabaseHas('order_payments', [
            'id' => $payment->id,
            'order_id' => $order->id,
        ]);
    }

    public function test_prune_follows_the_private_disk_for_every_profile(): void
    {
        foreach ([
            'vps' => 'private',
            'android' => 'private',
            'vercel' => 'private-s3',
        ] as $profile => $physicalDisk) {
            config(['profiles.active' => $profile]);

            Storage::fake($physicalDisk);
            Storage::fake('local');
            Storage::fake('public');

            $path = 'qris-proofs/'.$profile.'.png';
            Storage::disk($physicalDisk)->put($path, 'proof');

            $order = Order::factory()->create([
                'phone' => null,
                'status' => OrderStatus::Completed->value,
                'payment_method' => 'qris',
                'payment_proof' => $path,
                'completed_at' => Carbon::now()->subDays(120),
                'cancelled_at' => null,
            ]);

            $this->artisan('qris:prune')
                ->expectsOutputToContain("logical disk [private -> {$physicalDisk}]")
                ->assertExitCode(0);

            Storage::disk($physicalDisk)->assertMissing($path);
            Storage::disk('local')->assertMissing($path);
            Storage::disk('public')->assertMissing($path);
            $this->assertNull($order->fresh()->payment_proof);
        }
    }

    public function test_prune_processes_all_candidates_in_batches(): void
    {
        $paths = [];

        foreach (range(1, 5) as $index) {
            $path = 'qris-proofs/batch-'.$index.'.png';
            $paths[] = $path;

            $this->makeProofOrder($path, [
                'completed_at' => Carbon::now()->subDays(120),
            ]);
        }

        $this->artisan('qris:prune', ['--batch' => 2])
            ->expectsOutputToContain('Deleted 5 QRIS proof file(s)')
            ->assertExitCode(0);

        foreach ($paths as $path) {
            $this->proofDisk()->assertMissing($path);
        }

        $this->assertDatabaseCount('orders', 5);
        $this->assertSame(
            0,
            Order::query()->whereNotNull('payment_proof')->count(),
        );
    }

    public function test_file_deletes_happen_outside_a_database_transaction(): void
    {
        $path = 'qris-proofs/outside-transaction.png';
        $spy = $this->recordingDisk(StorageUrl::disk(StorageUrl::PRIVATE));
        $spy->put($path, 'proof');

        $this->makeProofOrder($path, [
            'completed_at' => Carbon::now()->subDays(120),
        ]);

        $baselineTransactionLevel = DB::transactionLevel();
        $this->artisan('qris:prune')->assertExitCode(0);

        $deleteOperations = array_values(array_filter(
            $spy->operations,
            static fn (array $operation): bool => $operation['operation'] === 'delete',
        ));

        $this->assertNotEmpty($deleteOperations);

        foreach ($deleteOperations as $operation) {
            $this->assertSame($baselineTransactionLevel, $operation['level']);
        }
    }
}
