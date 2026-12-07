<?php

namespace Tests\Feature\Receivable;

use App\Actions\Receivable\Exceptions\ReceivablePaymentException;
use App\Actions\Receivable\RecordReceivablePaymentAction;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\ReceivableService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ReceivablePaymentUseCaseTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => 'active',
        ]);
    }

    private function openOrder(int $total = 50_000): Order
    {
        return Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => $total,
        ]);
    }

    /**
     * Bagian SET dari UPDATE; kolom pada WHERE (mis. status != cancelled)
     * tidak boleh dihitung sebagai penulisan status.
     */
    private function setClause(string $sql): string
    {
        $where = strpos($sql, ' where ');

        return $where === false ? $sql : substr($sql, 0, $where);
    }

    public function test_overpayment_after_partial_payment_returns_422_and_writes_nothing(): void
    {
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);

        app(ReceivableService::class)->recordPayment($order, [
            'amount' => 30_000,
            'payment_method' => 'cash',
        ], $cashier);

        $response = $this->actingAs($cashier, 'web')->postJson(
            route('kasir.receivables.pay', ['order' => $order->public_id]),
            [
                'amount' => 20_001,
                'payment_method' => 'cash',
            ],
        );

        $response->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(30_000, $order->fresh()->paid_amount);
        $this->assertDatabaseCount('order_payments', 1);
    }

    public function test_overpayment_domain_exception_keeps_the_422_validation_contract(): void
    {
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);

        try {
            app(RecordReceivablePaymentAction::class)->handle($order, [
                'amount' => 60_000,
                'payment_method' => 'cash',
            ], $cashier);

            $this->fail('Overpayment should be rejected by the aggregate balance guard.');
        } catch (ReceivablePaymentException $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertDatabaseCount('order_payments', 0);
        $this->assertSame(0, $order->fresh()->paid_amount);
        $this->assertSame('unpaid', $order->fresh()->status->value);
    }

    public function test_cancelled_order_rejects_payment_and_writes_no_ledger_row(): void
    {
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);
        $order->update(['status' => 'cancelled']);

        try {
            app(RecordReceivablePaymentAction::class)->handle($order->fresh(), [
                'amount' => 10_000,
                'payment_method' => 'cash',
            ], $cashier);

            $this->fail('A cancelled order must not accept a receivable payment.');
        } catch (ReceivablePaymentException $e) {
            $this->assertSame(409, $e->status);
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertDatabaseCount('order_payments', 0);
        $fresh = $order->fresh();
        $this->assertSame('cancelled', $fresh->status->value);
        $this->assertSame(0, $fresh->paid_amount);
    }

    public function test_duplicate_void_is_idempotent_and_keeps_the_first_audit_note(): void
    {
        $admin = $this->admin();
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);
        $service = app(ReceivableService::class);

        $payment = $service->recordPayment($order, [
            'amount' => 50_000,
            'payment_method' => 'cash',
        ], $cashier);

        $first = $service->voidPayment($payment, $admin, 'Salah input');
        $second = $service->voidPayment($payment->fresh(), $admin, 'Duplikat');

        $this->assertNotNull($second->voided_at);
        $this->assertSame($first->voided_at?->toISOString(), $second->voided_at?->toISOString());
        $this->assertSame(1, substr_count((string) $second->note, 'Void:'));
        $this->assertStringContainsString('Salah input', (string) $second->note);
        $this->assertStringNotContainsString('Duplikat', (string) $second->note);

        $this->assertSame(0, $order->fresh()->paid_amount);
        $this->assertSame('unpaid', $order->fresh()->status->value);
        $this->assertDatabaseCount('order_payments', 1);
    }

    public function test_record_payment_recalculates_status_exactly_once(): void
    {
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);

        $ledgerReads = 0;
        $statusUpdates = 0;

        DB::listen(function (QueryExecuted $query) use (&$ledgerReads, &$statusUpdates): void {
            $sql = $query->sql;

            if (str_contains($sql, 'from "order_payments"')
                && str_contains($sql, '"order_payments"."order_id"')) {
                $ledgerReads++;
            }

            if (str_contains($sql, 'update "orders" set')
                && str_contains($this->setClause($sql), '"status"')) {
                $statusUpdates++;
            }
        });

        app(ReceivableService::class)->recordPayment($order, [
            'amount' => 50_000,
            'payment_method' => 'cash',
        ], $cashier);

        $this->assertSame('completed', $order->fresh()->status->value);
        $this->assertSame(1, $ledgerReads, 'The payment status must read the ledger once per write.');
        $this->assertSame(1, $statusUpdates, 'The order payment status must be written once per write.');
    }

    public function test_void_recalculates_status_exactly_once(): void
    {
        $admin = $this->admin();
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);
        $service = app(ReceivableService::class);

        $payment = $service->recordPayment($order, [
            'amount' => 50_000,
            'payment_method' => 'cash',
        ], $cashier);

        $ledgerReads = 0;
        $statusUpdates = 0;

        DB::listen(function (QueryExecuted $query) use (&$ledgerReads, &$statusUpdates): void {
            $sql = $query->sql;

            if (str_contains($sql, 'from "order_payments"')
                && str_contains($sql, '"order_payments"."order_id"')) {
                $ledgerReads++;
            }

            if (str_contains($sql, 'update "orders" set')
                && str_contains($this->setClause($sql), '"status"')) {
                $statusUpdates++;
            }
        });

        $service->voidPayment($payment, $admin, 'Salah input');

        $this->assertSame('unpaid', $order->fresh()->status->value);
        $this->assertSame(1, $ledgerReads, 'The void must read the ledger once.');
        $this->assertSame(1, $statusUpdates, 'The void must write the order status once.');
    }

    public function test_failed_ledger_write_rolls_back_the_balance_guard_and_payment(): void
    {
        $cashier = $this->cashier();
        $order = $this->openOrder(50_000);

        OrderPayment::created(function (): void {
            throw new RuntimeException('forced ledger failure');
        });

        try {
            app(RecordReceivablePaymentAction::class)->handle($order, [
                'amount' => 50_000,
                'payment_method' => 'cash',
            ], $cashier);

            $this->fail('The forced ledger failure should abort the payment use case.');
        } catch (RuntimeException $e) {
            $this->assertSame('forced ledger failure', $e->getMessage());
        }

        $fresh = $order->fresh();

        $this->assertDatabaseCount('order_payments', 0);
        $this->assertSame(0, $fresh->paid_amount);
        $this->assertSame('unpaid', $fresh->status->value);
    }
}
