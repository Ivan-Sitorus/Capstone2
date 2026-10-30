<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;

/**
 * Normalisasi nomor WhatsApp dan penyusunan pesan/tautan struk wa.me.
 *
 * Transaction: no.
 * Side effects: none (reads `receipt_whatsapp_template`).
 * Caller: CashierOrderController, receipt pages.
 */
class WhatsAppReceiptService
{
    /**
     * Normalkan nomor telepon Indonesia ke format internasional (prefiks 62).
     *
     * Aturan:
     *  - Buang semua karakter non-digit
     *  - Awalan "0" → ganti dengan "62"
     *  - Awalan "8" (tanpa prefiks "62") → tambahkan "62" di depan
     *  - Sudah diawali "62" → biarkan apa adanya
     */
    public function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', $raw);

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8') && ! str_starts_with($digits, '62')) {
            $digits = '62'.$digits;
        }

        return $digits;
    }

    /**
     * Validasi nomor telepon yang sudah dinormalkan: harus 10-15 digit, semuanya angka.
     */
    public function validatePhone(string $phone): bool
    {
        return (bool) preg_match('/^[0-9]{10,15}$/', $phone);
    }

    /**
     * Buat pesan WhatsApp untuk pesanan yang diberikan.
     *
     * Membaca setting `receipt_whatsapp_template` dan mengganti placeholder
     * `(link)` dengan URL struk.
     */
    public function generateMessage(Order $order): string
    {
        $template = Setting::get('receipt_whatsapp_template') ?? '';

        return str_replace('(link)', $order->receipt_url, $template);
    }

    /**
     * Bangun tautan click-to-chat wa.me untuk pesanan dan nomor telepon yang diberikan.
     *
     * Menormalkan nomor telepon, membuat pesan, melakukan URL-encode,
     * dan mengembalikan tautan wa.me lengkap.
     */
    public function buildWaMeLink(Order $order, string $phone): string
    {
        $normalizedPhone = $this->normalizePhone($phone);

        if (! $this->validatePhone($normalizedPhone)) {
            throw new \InvalidArgumentException("Invalid phone number: {$phone}");
        }

        $message = $this->generateMessage($order);
        $encoded = urlencode($message);

        return "https://wa.me/{$normalizedPhone}?text={$encoded}";
    }
}
