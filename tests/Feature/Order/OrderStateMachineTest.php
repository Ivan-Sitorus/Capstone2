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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
            [OrderStatus::Pending, OrderStatus::Completed],
            [OrderStatus::Pending, OrderStatus::Pending],
            [OrderStatus::Processing, OrderStatus::Pending],
            [OrderStatus::Processing, OrderStatus::Processing],
            [OrderStatus::Completed, OrderStatus::Processing],
            [OrderStatus::Completed, OrderStatus::Cancelled],
            [OrderStatus::Cancelled, OrderStatus::Processing],
            [OrderStatus::Cancelled, OrderStatus::Completed],
        ];

        foreach ($blocked as [$from, $to]) {
            $this->assertFalse($machine->canTransition($from, $to), "{$from->value} -> {$to->value} should be blocked");
        }

        $this->assertSame(
            [OrderStatus::Processing, OrderStatus::Cancelled],
            $machine->allowedTransitions(OrderStatus::Pending),
        );
        $this->assertSame([], $machine->allowedTransitions(OrderStatus::Completed));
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

    public function test_qris_acceptance_with_proof_uses_the_shared_processing_sequence(): void
    {
        Storage::fake(UploadQrisProofAction::DISK);
        Storage::disk(UploadQrisProofAction::DISK)->put('qris-proofs/proof.png', 'proof');

        $cashier = $this->cashier();
        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        $this->machine()->acceptQris($order, $cashier->id);
        $order->refresh();

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame(QrisStatus::Accepted, $order->qris_status);
        $this->assertNull($order->payment_proof);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertNotNull($order->processed_at);
        Storage::disk(UploadQrisProofAction::DISK)->assertMissing('qris-proofs/proof.png');
    }

    public function test_qris_acceptance_without_proof_writes_the_audit_note(): void
    {
        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
            'payment_proof' => null,
        ]);

        $this->machine()->acceptQris($order);
        $order->refresh();

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame(QrisStatus::Accepted, $order->qris_status);
        $this->assertSame('diterima tanpa bukti', $order->qris_note);
    }

    public function test_qris_rejection_requires_review_state_and_removes_the_proof(): void
    {
        Storage::fake(UploadQrisProofAction::DISK);
        Storage::disk(UploadQrisProofAction::DISK)->put('qris-proofs/proof.png', 'proof');

        $machine = $this->machine();
        $notInReview = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => null,
        ]);

        $this->assertTransitionFailure(
            fn () => $machine->rejectQrisProof($notInReview, 'Bukti buram'),
            'Bukti QRIS tidak dalam status review.',
        );

        $order = $this->makeOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        $machine->rejectQrisProof($order, 'Bukti buram.');
        $order->refresh();

        $this->assertSame(QrisStatus::Rejected, $order->qris_status);
        $this->assertSame('Bukti buram.', $order->rejection_note);
        $this->assertNull($order->payment_proof);
        Storage::disk(UploadQrisProofAction::DISK)->assertMissing('qris-proofs/proof.png');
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
