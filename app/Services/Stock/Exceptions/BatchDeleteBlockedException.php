<?php

namespace App\Services\Stock\Exceptions;

use RuntimeException;

/**
 * Raised when a batch still has stock movement or supplier payment history.
 * The history is the audit trail for stock and debt, so the batch must remain.
 */
final class BatchDeleteBlockedException extends RuntimeException
{
    /**
     * @param  list<string>  $blockers
     */
    public function __construct(public readonly array $blockers)
    {
        parent::__construct('Batch tidak dapat dihapus: '.implode(' dan ', $blockers).'.');
    }
}
