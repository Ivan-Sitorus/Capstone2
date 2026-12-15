<?php

namespace App\Services\Orders;

use RuntimeException;

/**
 * Kegagalan domain transisi pesanan.
 *
 * Domain tidak menyimpan status HTTP; controller memetakan
 * `isUnprocessable()` ke 422 (payload/metode tidak cocok) dan sisanya ke 409
 * (bentrok dengan state yang sudah berubah).
 */
final class OrderTransitionException extends RuntimeException
{
    private function __construct(
        string $message,
        private readonly bool $unprocessable = false,
    ) {
        parent::__construct($message);
    }

    public static function invalidStatus(): self
    {
        return new self('Status pesanan tidak valid.');
    }

    public static function paymentMethodMismatch(): self
    {
        return new self('Metode pembayaran tidak sesuai.', true);
    }

    public static function invalidTransition(): self
    {
        return new self('Transisi status tidak valid.');
    }

    public static function alreadyProcessed(): self
    {
        return new self('Pesanan sudah diproses oleh kasir lain.');
    }

    public static function alreadyAccepted(): self
    {
        return new self('Pesanan sudah diterima oleh kasir lain.');
    }

    public static function qrisAcceptanceRequired(): self
    {
        return new self('Pesanan QRIS harus diterima melalui konfirmasi QRIS.');
    }

    public static function expired(): self
    {
        return new self('Pesanan sudah kedaluwarsa.');
    }

    public static function cannotCancel(): self
    {
        return new self('Pesanan ini tidak dapat dibatalkan.');
    }

    public static function unpaid(): self
    {
        return new self('Pesanan belum lunas. Konfirmasi pembayaran terlebih dahulu.');
    }

    public static function qrisNotInReview(): self
    {
        return new self('Bukti QRIS tidak dalam status review.');
    }

    public static function qrisAlreadyHandled(): self
    {
        return new self('Bukti QRIS sudah diproses oleh kasir lain.');
    }

    public static function payLaterHasPayment(): self
    {
        return new self('Piutang ini sudah memiliki pembayaran. Hubungi admin untuk membatalkan pembayaran.');
    }

    public function isUnprocessable(): bool
    {
        return $this->unprocessable;
    }
}
