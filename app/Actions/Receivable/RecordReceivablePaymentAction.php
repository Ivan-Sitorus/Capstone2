<?php

namespace App\Actions\Receivable;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;

/**
 * Use case: record one receivable payment.
 *
 * Transaction: yes. One SqliteRetry unit wraps one DB::transaction
 * (`BEGIN IMMEDIATE`); callers never nest another retry around this unit.
 * Balance guard: ReceivablePaymentLedger applies one conditional UPDATE against
 * the active payment aggregate; its affected-row check is the only balance
 * precheck.
 * Side effects: order_payments insert. OrderPaymentObserver recalculates the
 * order payment status exactly once; this action never calls it explicitly.
 * Caller: ReceivableService.
 */
final class RecordReceivablePaymentAction
{
    public function __construct(
        private readonly ReceivablePaymentLedger $ledger,
    ) {}

    /**
     * @param  array{amount: int|string, payment_method: string, payment_date?: mixed, note?: ?string}  $data
     */
    public function handle(Order $order, array $data, User $actor): OrderPayment
    {
        return SqliteRetry::run(fn (): OrderPayment => DB::transaction(
            fn (): OrderPayment => $this->ledger->record($order, $data, $actor),
            1,
        ));
    }
}
