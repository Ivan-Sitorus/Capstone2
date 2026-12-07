<?php

namespace App\Services\Stock\Exceptions;

use RuntimeException;

/**
 * Raised when a batch edit would push the total cost below what was already
 * paid to the supplier. The caller keeps the current row and shows the amount
 * that is already paid.
 */
final class BatchUpdateBlockedException extends RuntimeException
{
    public function __construct(
        public readonly float $totalPaid,
        public readonly float $totalCost,
    ) {
        parent::__construct('Total harga tidak boleh kurang dari total dibayar.');
    }
}
