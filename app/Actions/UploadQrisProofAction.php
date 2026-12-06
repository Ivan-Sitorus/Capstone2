<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Support\Database\SqliteRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Use case: menyimpan bukti QRIS dan menandai status bukti terkirim.
 *
 * Transaction: immediate transaction (SQLite BEGIN IMMEDIATE) with SqliteRetry
 * for idempotent busy retries. File disk ditulis dan dihapus di luar transaksi.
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

        // Jalur cepat memakai model yang di-bind request; pemeriksaan yang
        // mengikat tetap diulang di dalam transaksi terhadap baris terbaru.
        if ($order->qris_status !== null && $order->qris_resubmit_attempts >= self::MAX_RESUBMIT_ATTEMPTS) {
            return response()->json([
                'message' => 'Batas pengunggahan ulang bukti QRIS ('.self::MAX_RESUBMIT_ATTEMPTS.' kali) telah tercapai.',
            ], 409);
        }

        $path = $request->file('proof')->store(self::DIRECTORY, self::DISK);

        try {
            // The unit is idempotent: it re-reads the row, applies one guarded
            // update, and never touches the filesystem. BEGIN IMMEDIATE
            // serialises writers; SqliteRetry only retries SQLITE_BUSY.
            $result = SqliteRetry::run(fn (): array => DB::transaction(function () use ($order, $path): array {
                $fresh = Order::query()->find($order->id);

                if ($fresh === null || $fresh->status !== OrderStatus::Pending) {
                    return [
                        'outcome' => 'conflict',
                        'message' => 'Status pesanan sudah berubah.',
                        'old_proof' => null,
                        'order_code' => null,
                    ];
                }

                // Unggahan setelah bukti pertama adalah pengunggahan ulang, baik
                // ketika kasir menolak maupun ketika pelanggan mengganti bukti.
                $isResubmit = $fresh->qris_status !== null;
                $attempts = $fresh->qris_resubmit_attempts;

                if ($isResubmit && $attempts >= self::MAX_RESUBMIT_ATTEMPTS) {
                    return [
                        'outcome' => 'capped',
                        'message' => 'Batas pengunggahan ulang bukti QRIS ('.self::MAX_RESUBMIT_ATTEMPTS.' kali) telah tercapai.',
                        'old_proof' => null,
                        'order_code' => null,
                    ];
                }

                $updates = [
                    'payment_proof' => $path,
                    'payment_method' => PaymentMethod::Qris->value,
                    'rejection_note' => null,
                    'qris_note' => null,
                    'qris_status' => QrisStatus::ProofSubmitted->value,
                ];

                if ($isResubmit) {
                    $updates['qris_resubmit_attempts'] = $attempts + 1;
                }

                $affected = Order::query()
                    ->whereKey($order->id)
                    ->where('status', OrderStatus::Pending->value)
                    ->where('qris_resubmit_attempts', $attempts)
                    ->update($updates);

                if ($affected !== 1) {
                    return [
                        'outcome' => 'conflict',
                        'message' => 'Status pesanan sudah berubah.',
                        'old_proof' => null,
                        'order_code' => null,
                    ];
                }

                return [
                    'outcome' => 'ok',
                    'message' => 'Bukti berhasil dikirim',
                    'old_proof' => $fresh->payment_proof,
                    'order_code' => $fresh->order_code,
                ];
            }, 1));
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }

        if ($result['outcome'] !== 'ok') {
            Storage::disk(self::DISK)->delete($path);

            return response()->json(['message' => $result['message']], 409);
        }

        if ($result['old_proof'] && $result['old_proof'] !== $path) {
            Storage::disk(self::DISK)->delete($result['old_proof']);
        }

        return response()->json([
            'message' => $result['message'],
            'order_code' => $result['order_code'],
        ]);
    }
}
