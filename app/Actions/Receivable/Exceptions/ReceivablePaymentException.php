<?php

namespace App\Actions\Receivable\Exceptions;

use App\Support\Formatter;
use Illuminate\Validation\ValidationException;

/**
 * Domain rejection raised by the receivable payment use cases.
 *
 * It extends ValidationException on purpose: HTTP callers already map this to
 * 422 and Filament actions already catch it, so moving the checks into an
 * action cannot turn an expected rejection into a 500.
 */
final class ReceivablePaymentException extends ValidationException
{
    public static function notPayLater(): self
    {
        return self::withMessages([
            'amount' => 'Pesanan ini bukan pesanan bayar nanti.',
        ]);
    }

    public static function invalidAmount(): self
    {
        return self::withMessages([
            'amount' => 'Jumlah pembayaran harus lebih dari 0.',
        ]);
    }

    public static function invalidMethod(): self
    {
        return self::withMessages([
            'payment_method' => 'Metode pembayaran tidak valid.',
        ]);
    }

    public static function exceedsRemaining(int $remaining): self
    {
        return self::withMessages([
            'amount' => 'Jumlah pembayaran melebihi sisa hutang ('.Formatter::rupiah($remaining).').',
        ]);
    }

    /**
     * A cancelled order is a state conflict, not a validation error. The
     * exception keeps the ValidationException contract for Filament, but
     * carries 409 so HTTP controllers can map it without guessing.
     */
    public static function cancelledOrder(): self
    {
        $exception = self::withMessages([
            'amount' => 'Pesanan sudah dibatalkan dan tidak dapat menerima pembayaran.',
        ]);

        $exception->status = 409;

        return $exception;
    }
}
