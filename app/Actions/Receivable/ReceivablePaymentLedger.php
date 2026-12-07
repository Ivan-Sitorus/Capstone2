<?php

namespace App\Actions\Receivable;

use App\Actions\Receivable\Exceptions\ReceivablePaymentException;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Shared write collaborator for one receivable payment row.
 *
 * It owns no transaction and no retry: the calling use case opens exactly one
 * `BEGIN IMMEDIATE` unit and calls `record()` inside it. This lets the regular
 * payment action and the receivable-creation action share the aggregate balance
 * guard without one Action calling another Action.
 *
 * Side effects: order_payments insert. OrderPaymentObserver recalculates the
 * order payment status exactly once on create; this class never calls it.
 */
final class ReceivablePaymentLedger
{
    /**
     * @param  array{amount: int|string, payment_method: string, payment_date?: mixed, note?: ?string}  $data
     */
    public function record(Order $order, array $data, User $actor): OrderPayment
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Receivable payments must be recorded inside the caller transaction.');
        }

        $current = Order::query()->whereKey($order->getKey())->firstOrFail();

        if ($current->payment_method !== PaymentMethod::PayLater) {
            throw ReceivablePaymentException::notPayLater();
        }

        $amount = (int) ($data['amount'] ?? 0);

        if ($amount <= 0) {
            throw ReceivablePaymentException::invalidAmount();
        }

        $method = PaymentMethod::tryFrom((string) ($data['payment_method'] ?? ''));

        if ($method === null || $method === PaymentMethod::PayLater) {
            throw ReceivablePaymentException::invalidMethod();
        }

        // Conditional aggregate guard. There is deliberately no read-then
        // compare precheck: the affected-row count is authoritative for both a
        // single payment and a stale snapshot from another cashier. The status
        // filter keeps a cancelled order from growing a ledger row while its
        // observer deliberately skips status projection. A failed guard is
        // re-read only to build the matching message.
        $guarded = Order::query()
            ->whereKey($current->getKey())
            ->where('payment_method', PaymentMethod::PayLater->value)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->whereRaw(ReceivableLedger::paidAmountSql().' + ? <= orders.total_amount', [$amount])
            ->update(['updated_at' => now()]);

        if ($guarded !== 1) {
            $latest = Order::query()->whereKey($current->getKey())->firstOrFail();

            if ($latest->status === OrderStatus::Cancelled) {
                throw ReceivablePaymentException::cancelledOrder();
            }

            throw ReceivablePaymentException::exceedsRemaining($latest->remaining_amount);
        }

        // Re-read after the guard so the ledger row is attached to the state
        // that is actually committed. The created observer performs the single
        // status recalculation.
        $current = Order::query()->whereKey($current->getKey())->firstOrFail();

        $payment = $current->orderPayments()->create([
            'amount' => $amount,
            'payment_date' => $data['payment_date'] ?? now(),
            'payment_method' => $method->value,
            'cashier_id' => $actor->id,
            'note' => $data['note'] ?? null,
        ]);

        return $payment->refresh();
    }
}
