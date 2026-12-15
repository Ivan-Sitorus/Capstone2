<?php

namespace Tests\Feature\Order;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\OrderProcessingService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\OrderTransitionException;
use App\Services\Orders\SubmittedOrderReaper;
use App\Services\ReceivableService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDOException;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionType;
use ReflectionUnionType;
use Tests\TestCase;

class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private function machine(): OrderStateMachine
    {
        return app(OrderStateMachine::class);
    }

    private function cashier(): User
    {
        return User::factory()->create(['role' => 'cashier']);
    }

    private function makeOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 20000,
        ], $overrides));
    }

    private function assertTransitionFailure(callable $callback, string $message, bool $unprocessable = false): void
    {
        try {
            $callback();
            $this->fail('Transisi seharusnya ditolak.');
        } catch (OrderTransitionException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($unprocessable, $e->isUnprocessable());
        }
    }

    public function test_transition_map_allows_only_the_documented_edges(): void
    {
        $machine = $this->machine();

        $allowed = [
            [OrderStatus::Draft, OrderStatus::Submitted],
            [OrderStatus::Draft, OrderStatus::Cancelled],
            [OrderStatus::Submitted, OrderStatus::Pending],
            [OrderStatus::Submitted, OrderStatus::Cancelled],
            [OrderStatus::Pending, OrderStatus::Processing],
            [OrderStatus::Pending, OrderStatus::Cancelled],
            [OrderStatus::Processing, OrderStatus::Completed],
            [OrderStatus::Processing, OrderStatus::Cancelled],
            [OrderStatus::Unpaid, OrderStatus::Completed],
            [OrderStatus::Unpaid, OrderStatus::Cancelled],
        ];

        foreach ($allowed as [$from, $to]) {
            $this->assertTrue($machine->canTransition($from, $to), "{$from->value} -> {$to->value} should be allowed");
        }

        $blocked = [
            [OrderStatus::Draft, OrderStatus::Pending],
            [OrderStatus::Draft, OrderStatus::Processing],
            [OrderStatus::Draft, OrderStatus::Completed],
            [OrderStatus::Draft, OrderStatus::Unpaid],
            [OrderStatus::Draft, OrderStatus::Draft],
            [OrderStatus::Submitted, OrderStatus::Processing],
            [OrderStatus::Submitted, OrderStatus::Completed],
            [OrderStatus::Pending, OrderStatus::Draft],
            [OrderStatus::Pending, OrderStatus::Submitted],
            [OrderStatus::Pending, OrderStatus::Completed],
            [OrderStatus::Pending, OrderStatus::Pending],
            [OrderStatus::Processing, OrderStatus::Draft],
            [OrderStatus::Processing, OrderStatus::Pending],
            [OrderStatus::Processing, OrderStatus::Processing],
            [OrderStatus::Completed, OrderStatus::Draft],
            [OrderStatus::Completed, OrderStatus::Processing],
            [OrderStatus::Completed, OrderStatus::Cancelled],
            [OrderStatus::Cancelled, OrderStatus::Draft],
            [OrderStatus::Cancelled, OrderStatus::Processing],
            [OrderStatus::Cancelled, OrderStatus::Completed],
            [OrderStatus::Unpaid, OrderStatus::Draft],
        ];

        foreach ($blocked as [$from, $to]) {
            $this->assertFalse($machine->canTransition($from, $to), "{$from->value} -> {$to->value} should be blocked");
        }

        $this->assertSame(
            [OrderStatus::Submitted, OrderStatus::Cancelled],
            $machine->allowedTransitions(OrderStatus::Draft),
        );
        $this->assertSame(
            [OrderStatus::Pending, OrderStatus::Cancelled],
            $machine->allowedTransitions(OrderStatus::Submitted),
        );
        $this->assertSame(
            [OrderStatus::Processing, OrderStatus::Cancelled],
            $machine->allowedTransitions(OrderStatus::Pending),
        );
        $this->assertSame([], $machine->allowedTransitions(OrderStatus::Completed));
    }

    public function test_accept_submitted_moves_to_pending_and_records_cashier(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder(['status' => OrderStatus::Submitted->value]);

        $this->machine()->acceptSubmitted($order, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNull($order->processed_at);
    }

    public function test_accept_submitted_rejects_a_lost_update_with_a_clear_exception(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder(['status' => OrderStatus::Submitted->value]);
        $stale = Order::findOrFail($order->id);

        // Reaper/kasir lain lebih dulu membatalkan pesanan setelah model ini dibaca.
        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Cancelled->value,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptSubmitted($stale, $cashier->id),
            'Pesanan sudah diterima oleh kasir lain.',
        );

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_accept_submitted_requires_submitted_status(): void
    {
        $order = $this->makeOrder(['status' => OrderStatus::Pending->value]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptSubmitted($order),
            'Status pesanan tidak valid.',
        );

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_accept_submitted_rejects_qris_orders(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
            'payment_proof' => null,
            'cashier_id' => null,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptSubmitted($order, $cashier->id),
            'Pesanan QRIS harus diterima melalui konfirmasi QRIS.',
        );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertNull($fresh->qris_status);
    }

    public function test_accept_submitted_rejects_an_expired_submitted_order(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'cashier_id' => null,
        ]);
        $staleAt = now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => $staleAt->toDateTimeString(),
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptSubmitted($order, $cashier->id),
            'Pesanan sudah kedaluwarsa.',
        );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertSame($staleAt->toDateTimeString(), $fresh->updated_at->toDateTimeString());
    }

    public function test_qris_acceptance_rejects_an_expired_submitted_order(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
            'payment_proof' => null,
            'cashier_id' => null,
        ]);
        $staleAt = now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => $staleAt->toDateTimeString(),
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptQris($order),
            'Pesanan sudah kedaluwarsa.',
        );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertNull($fresh->qris_status);
    }

    public function test_start_processing_requires_pending_status(): void
    {
        $order = $this->makeOrder(['status' => OrderStatus::Processing->value]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->startProcessing($order),
            'Status pesanan tidak valid.',
        );

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_start_processing_requires_the_expected_payment_method(): void
    {
        $order = $this->makeOrder(['payment_method' => PaymentMethod::Qris->value]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->startProcessing($order, PaymentMethod::Cash),
            'Metode pembayaran tidak sesuai.',
            unprocessable: true,
        );

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_start_processing_rejects_a_lost_update(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder();
        $stale = Order::findOrFail($order->id);

        // Kasir lain memproses lebih dulu setelah model ini dibaca.
        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Processing->value,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->startProcessing($stale, PaymentMethod::Cash, $cashier->id),
            'Pesanan sudah diproses oleh kasir lain.',
        );

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_processing_sets_audit_fields_and_completion_keeps_them(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder();
        $machine = $this->machine();

        $machine->startProcessing($order, PaymentMethod::Cash, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNotNull($order->processed_at);

        $machine->complete($order, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNotNull($order->completed_at);
    }

    public function test_completion_is_blocked_for_an_unpaid_pay_later_order(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->complete($order),
            'Pesanan belum lunas. Konfirmasi pembayaran terlebih dahulu.',
        );

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
    }

    public function test_cancellation_sets_the_audit_note_and_rejects_final_states(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder();
        $machine = $this->machine();

        $machine->cancel($order, 'Salah pesan', $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('Salah pesan', $order->rejection_note);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNotNull($order->cancelled_at);

        $completed = $this->makeOrder(['status' => OrderStatus::Completed->value]);

        $this->assertTransitionFailure(
            fn () => $machine->cancel($completed, 'Terlambat'),
            'Pesanan ini tidak dapat dibatalkan.',
        );
    }

    public function test_pay_later_with_a_payment_cannot_be_cancelled(): void
    {
        $cashier = $this->cashier();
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

        $this->assertTransitionFailure(
            fn () => $this->machine()->cancel($order->fresh(), 'Batal'),
            'Piutang ini sudah memiliki pembayaran. Hubungi admin untuk membatalkan pembayaran.',
        );

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
    }

    public function test_cancellation_is_rejected_for_a_partially_paid_order(): void
    {
        $cashier = $this->cashier();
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

        $this->assertTransitionFailure(
            fn () => $this->machine()->cancel($order->fresh(), 'Batal'),
            'Piutang ini sudah memiliki pembayaran. Hubungi admin untuk membatalkan pembayaran.',
        );

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
    }

    public function test_cancellation_is_rejected_when_the_loaded_payment_relation_is_stale(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        $stale = Order::findOrFail($order->id);
        $stale->load('orderPayments');

        $this->assertCount(0, $stale->orderPayments);
        $this->assertSame(0, $stale->paid_amount);

        // Pembayaran masuk setelah model ini memuat relasi kosong.
        OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 10000,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_date' => now(),
            'cashier_id' => $cashier->id,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->cancel($stale, 'Batal'),
            'Piutang ini sudah memiliki pembayaran. Hubungi admin untuk membatalkan pembayaran.',
        );

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
        $this->assertDatabaseHas('order_payments', [
            'order_id' => $order->id,
            'amount' => 10000,
            'voided_at' => null,
        ]);
    }

    public function test_completion_is_rejected_when_the_payment_was_voided_after_loading(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        // Baris pembayaran dibuat tanpa observer agar status pesanan tetap
        // Unpaid sampai complete() pertama dijalankan.
        $payment = OrderPayment::withoutEvents(fn () => OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 50000,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_date' => now(),
            'cashier_id' => $cashier->id,
        ]));

        $stale = Order::findOrFail($order->id);
        $stale->load('orderPayments');
        $this->assertTrue($stale->is_paid);

        $machine = $this->machine();
        $machine->complete($stale);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);

        // Void membuat pesanan kembali Unpaid, tetapi model `$stale` masih
        // menyimpan relasi pembayaran lama dan status Unpaid.
        app(ReceivableService::class)->voidPayment($payment, $admin, 'Koreksi');
        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);

        $this->assertTransitionFailure(
            fn () => $machine->complete($stale),
            'Pesanan belum lunas. Konfirmasi pembayaran terlebih dahulu.',
        );

        $this->assertSame(OrderStatus::Unpaid, $order->fresh()->status);
        $this->assertNull($order->fresh()->completed_at);
    }

    public function test_pay_later_settlement_sets_and_void_clears_completed_at(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        $payment = $service->recordPayment($order, [
            'amount' => 50000,
            'payment_method' => 'cash',
        ], $cashier);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertNotNull($order->completed_at);

        $service->voidPayment($payment, $admin, 'Koreksi');

        $order->refresh();
        $this->assertSame(OrderStatus::Unpaid, $order->status);
        $this->assertNull($order->completed_at);
    }

    public function test_qris_acceptance_rejects_a_resubmitted_proof_and_keeps_files(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/old.png', 'old');
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/new.png', 'new');

        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/old.png',
        ]);

        $stale = Order::findOrFail($order->id);

        // Pelanggan mengunggah ulang bukti setelah kasir membuka detail.
        DB::table('orders')->where('id', $order->id)->update([
            'payment_proof' => 'qris-proofs/new.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'qris_resubmit_attempts' => 1,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->acceptQrisProof($stale),
            'Bukti QRIS sudah diproses oleh kasir lain.',
        );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/new.png', $fresh->payment_proof);

        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/new.png');
        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/old.png');
    }

    public function test_qris_rejection_rejects_a_resubmitted_proof_and_keeps_files(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/old.png', 'old');
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/new.png', 'new');

        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/old.png',
        ]);

        $stale = Order::findOrFail($order->id);

        DB::table('orders')->where('id', $order->id)->update([
            'payment_proof' => 'qris-proofs/new.png',
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'qris_resubmit_attempts' => 1,
        ]);

        $this->assertTransitionFailure(
            fn () => $this->machine()->rejectQrisProof($stale, 'Bukti buram.'),
            'Bukti QRIS sudah diproses oleh kasir lain.',
        );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/new.png', $fresh->payment_proof);

        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/new.png');
        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/old.png');
    }

    public function test_qris_acceptance_with_proof_moves_to_pending_and_can_then_be_processed(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        $this->machine()->acceptQris($order, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(QrisStatus::Accepted, $order->qris_status);
        $this->assertNull($order->payment_proof);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNull($order->processed_at);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');

        $this->machine()->startProcessing($order, null, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertNotNull($order->processed_at);
    }

    public function test_qris_acceptance_without_proof_writes_the_audit_note_and_moves_to_pending(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
            'payment_proof' => null,
        ]);

        $this->machine()->acceptQris($order);
        $order->refresh();

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(QrisStatus::Accepted, $order->qris_status);
        $this->assertSame('diterima tanpa bukti', $order->qris_note);
    }

    public function test_qris_rejection_requires_review_state_and_removes_the_proof(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $machine = $this->machine();
        $notInReview = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
        ]);

        $this->assertTransitionFailure(
            fn () => $machine->rejectQrisProof($notInReview, 'Bukti buram'),
            'Bukti QRIS tidak dalam status review.',
        );

        foreach ([OrderStatus::Submitted, OrderStatus::Pending] as $status) {
            Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

            $order = $this->makeOrder([
                'status' => $status->value,
                'payment_method' => PaymentMethod::Qris->value,
                'qris_status' => QrisStatus::ProofSubmitted->value,
                'payment_proof' => 'qris-proofs/proof.png',
            ]);

            $machine->rejectQrisProof($order, 'Bukti buram.');
            $order->refresh();

            $this->assertSame($status, $order->status);
            $this->assertSame(QrisStatus::Rejected, $order->qris_status);
            $this->assertSame('Bukti buram.', $order->rejection_note);
            $this->assertNull($order->payment_proof);
            Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');
        }
    }

    public function test_payment_status_projection_is_owned_by_the_state_machine(): void
    {
        $this->assertSame(OrderStatus::Unpaid, OrderStateMachine::statusForPayment(50000, 49999.0));
        $this->assertSame(OrderStatus::Completed, OrderStateMachine::statusForPayment(50000, 50000.0));

        $order = $this->makeOrder([
            'status' => OrderStatus::Unpaid->value,
            'payment_method' => PaymentMethod::PayLater->value,
            'total_amount' => 50000,
        ]);

        OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 50000,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_date' => now(),
            'cashier_id' => $this->cashier()->id,
        ]);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_use_cases_run_without_an_http_request(): void
    {
        $order = $this->makeOrder();

        app(OrderProcessingService::class)->confirmCash($order);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_each_transition_unit_retries_a_sqlite_busy_update(): void
    {
        $cashier = $this->cashier();
        $machine = $this->machine();

        $pending = $this->makeOrder();
        $this->assertTransitionRetriesOnBusy(
            fn () => $machine->startProcessing($pending, PaymentMethod::Cash, $cashier->id),
        );
        $this->assertSame(OrderStatus::Processing, $pending->fresh()->status);

        $processing = $this->makeOrder(['status' => OrderStatus::Processing->value]);
        $this->assertTransitionRetriesOnBusy(
            fn () => $machine->complete($processing, $cashier->id),
        );
        $this->assertSame(OrderStatus::Completed, $processing->fresh()->status);

        $cancellable = $this->makeOrder();
        $this->assertTransitionRetriesOnBusy(
            fn () => $machine->cancel($cancellable, 'Batal', $cashier->id),
        );
        $this->assertSame(OrderStatus::Cancelled, $cancellable->fresh()->status);

        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $qris = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        $this->assertTransitionRetriesOnBusy(
            fn () => $machine->rejectQrisProof($qris, 'Bukti buram.'),
        );

        $qris->refresh();
        $this->assertSame(QrisStatus::Rejected, $qris->qris_status);
        Storage::disk(UploadQrisProofAction::disk())->assertMissing('qris-proofs/proof.png');

        $submitted = $this->makeOrder(['status' => OrderStatus::Submitted->value]);
        $this->assertTransitionRetriesOnBusy(
            fn () => $machine->acceptSubmitted($submitted, $cashier->id),
        );
        $this->assertSame(OrderStatus::Pending, $submitted->fresh()->status);
    }

    /**
     * Run a transition while the first guarded order update fails with
     * SQLITE_BUSY. Only the SqliteRetry wrapper makes the second attempt
     * happen; without it the exception escapes the transition.
     */
    private function assertTransitionRetriesOnBusy(callable $transition): void
    {
        $attempts = 0;

        DB::listen(function (QueryExecuted $query) use (&$attempts): void {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'update "orders"')
                || ! str_contains($query->sql, '"status"')) {
                return;
            }

            $attempts++;

            if ($attempts === 1) {
                $previous = new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
                $previous->errorInfo = ['HY000', 5, 'database is locked'];

                throw new QueryException('sqlite', $query->sql, $query->bindings, $previous);
            }
        });

        $transition();

        $this->assertSame(2, $attempts, 'The transition must retry the busy unit once.');
    }

    public function test_domain_and_use_case_layers_have_no_http_types(): void
    {
        foreach ([OrderStateMachine::class, OrderProcessingService::class] as $class) {
            $reflection = new ReflectionClass($class);

            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    $this->assertTypeIsNotHttp($parameter->getType(), $class.'::'.$method->getName());
                }

                $this->assertTypeIsNotHttp($method->getReturnType(), $class.'::'.$method->getName());
            }

            $source = (string) file_get_contents((string) $reflection->getFileName());

            $this->assertStringNotContainsString('Illuminate\\Http\\', $source);
            $this->assertStringNotContainsString('JsonResponse', $source);
        }
    }

    private function assertTypeIsNotHttp(?ReflectionType $type, string $location): void
    {
        if ($type === null) {
            return;
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                $this->assertTypeIsNotHttp($inner, $location);
            }

            return;
        }

        $name = $type->getName();

        $this->assertFalse(
            str_starts_with($name, 'Illuminate\\Http\\') || str_starts_with($name, 'Inertia\\'),
            "HTTP type {$name} leaked into {$location}.",
        );
    }
}
