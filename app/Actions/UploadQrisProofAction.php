<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Use case: menyimpan bukti QRIS dan menandai status bukti terkirim.
 *
 * Transaction: yes (update order); file disk ditulis dan dihapus di luar transaksi.
 * Side effects: orders, local disk `qris-proofs`.
 * Caller: CustomerPaymentController, CashierOrderController.
 */
class UploadQrisProofAction
{
    /** Batas jumlah pengunggahan ulang bukti QRIS. */
    public const MAX_RESUBMIT_ATTEMPTS = 3;

    /** Disk privat: bukti tidak boleh bisa diakses lewat URL publik. */
    public const DISK = 'local';

    public const DIRECTORY = 'qris-proofs';

    public function handle(Request $request, Order $order): JsonResponse
    {
        $request->validate([
            'proof' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if ($order->status !== OrderStatus::Pending) {
            return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
        }

        // Unggahan setelah bukti pertama adalah pengunggahan ulang, baik ketika
        // kasir menolak maupun ketika pelanggan mengganti bukti sendiri.
        $isResubmit = $order->qris_status !== null;

        if ($isResubmit && $order->qris_resubmit_attempts >= self::MAX_RESUBMIT_ATTEMPTS) {
            return response()->json([
                'message' => 'Batas pengunggahan ulang bukti QRIS ('.self::MAX_RESUBMIT_ATTEMPTS.' kali) telah tercapai.',
            ], 409);
        }

        $oldProof = $order->payment_proof;
        $path = $request->file('proof')->store(self::DIRECTORY, self::DISK);

        try {
            DB::transaction(function () use ($order, $path, $isResubmit) {
                $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

                if ($fresh->status !== OrderStatus::Pending) {
                    throw new \RuntimeException('Status pesanan sudah berubah.');
                }

                $updates = [
                    'payment_proof' => $path,
                    'payment_method' => PaymentMethod::Qris->value,
                    'rejection_note' => null,
                    'qris_note' => null,
                    'qris_status' => QrisStatus::ProofSubmitted->value,
                ];

                if ($isResubmit) {
                    $updates['qris_resubmit_attempts'] = $fresh->qris_resubmit_attempts + 1;
                }

                $fresh->update($updates);
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }

        if ($oldProof) {
            Storage::disk(self::DISK)->delete($oldProof);
        }

        return response()->json([
            'message' => 'Bukti berhasil dikirim',
            'order_code' => $order->fresh()->order_code,
        ]);
    }
}
