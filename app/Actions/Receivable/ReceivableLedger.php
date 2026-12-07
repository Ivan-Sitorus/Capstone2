<?php

namespace App\Actions\Receivable;

/**
 * Shared SQL for the receivable payment ledger.
 *
 * The `orders` alias is part of the contract: read filters and the conditional
 * balance guard both apply this subquery to an `orders` query, so the two
 * definitions of "paid" cannot drift apart.
 */
final class ReceivableLedger
{
    public static function paidAmountSql(): string
    {
        return '(SELECT COALESCE(SUM(op.amount), 0) FROM order_payments op WHERE op.order_id = orders.id AND op.voided_at IS NULL)';
    }
}
