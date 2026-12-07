<?php

namespace App\Actions\Receivable;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Support\Database\SqliteRetry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Use case: void one receivable payment row without deleting its audit trail.
 *
 * Transaction: yes. One SqliteRetry unit wraps one DB::transaction
 * (`BEGIN IMMEDIATE`).
 * Idempotency: the conditional `voided_at IS NULL` update lets exactly one
 * caller append the audit note; a duplicate call re-reads and returns the
 * already-voided row unchanged.
 * Side effects: order_payments update; the order payment status is recalculated
 * exactly once after a successful void (query-builder updates do not fire the
 * OrderPaymentObserver).
 * Caller: ReceivableService (Filament RiwayatBayar action).
 */
final class VoidReceivablePaymentAction
{
    public function handle(OrderPayment $payment, User $actor, string $reason): OrderPayment
    {
        $this->authorize($actor);

        return SqliteRetry::run(fn (): OrderPayment => DB::transaction(function () use ($payment, $reason): OrderPayment {
            $current = OrderPayment::query()->whereKey($payment->getKey())->firstOrFail();

            if ($current->voided_at !== null) {
                return $current;
            }

            $note = trim((string) $current->note);
            $voidNote = 'Void: '.$reason;
            $voidedNote = $note === '' ? $voidNote : $note.' | '.$voidNote;

            $affected = OrderPayment::query()
                ->whereKey($current->getKey())
                ->whereNull('voided_at')
                ->update([
                    'voided_at' => now(),
                    'note' => $voidedNote,
                ]);

            if ($affected !== 1) {
                return OrderPayment::query()->whereKey($current->getKey())->firstOrFail();
            }

            Order::query()->whereKey($current->order_id)->firstOrFail()->recalculatePaymentStatus();

            return OrderPayment::query()->whereKey($current->getKey())->firstOrFail();
        }, 1));
    }

    private function authorize(User $actor): void
    {
        if ($actor->role !== UserRole::Admin) {
            throw new AuthorizationException('Hanya admin yang dapat membatalkan pembayaran.');
        }
    }
}
