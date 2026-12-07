<?php

namespace App\Services\Stock\Exceptions;

use RuntimeException;

/**
 * Raised when the quantity loaded by the page no longer matches the row that
 * would be changed. The transaction re-reads the row, so this is the optimistic
 * lock check that prevents one stale edit from overwriting a newer quantity.
 */
final class BatchConcurrentModificationException extends RuntimeException
{
    public function __construct(string $message = 'Jumlah batch sudah berubah. Muat ulang halaman lalu coba lagi.')
    {
        parent::__construct($message);
    }
}
