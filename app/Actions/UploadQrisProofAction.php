<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Support\Database\SqliteRetry;
use App\Support\StorageUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Use case: menyimpan bukti QRIS dan memajukan status bukti.
 *
 * Untuk pesanan Draft, unggahan bukti adalah commit point QRIS: conditional
 * update atomik memindahkan Draft -> Submitted dengan payment_method qris,
 * qris_status proof_submitted, dan updated_at sekarang sehingga TTL penerimaan
 * kasir dimulai (atau direset). Jalur lewati unggah bukti tetap memakai
 * qris-init (ChooseQrisAction) untuk mengonfirmasi Draft tanpa bukti.
 *
 * Untuk pesanan Submitted/Pending QRIS yang belum diterima, bukti dapat
 * diunggah atau diunggah ulang (termasuk setelah ditolak) tanpa memulai ulang
 * TTL penerimaan kasir dan dengan batas tiga kali unggah ulang.
 *
 * Transaction: immediate transaction (SQLite BEGIN IMMEDIATE) with SqliteRetry
 * for idempotent busy retries. Berkas baru ditulis sebelum transaksi dan berkas
 * lama dihapus setelah transaksi selesai; tidak ada I/O berkas di dalam
 * transaksi. Disk mengikuti pemetaan logis `private` per profil.
 * Side effects: orders, disk logis `private` (`qris-proofs`).
 * Caller: CustomerPaymentController, CashierOrderController.
 */
class UploadQrisProofAction
{
    /** Batas jumlah pengunggahan ulang bukti QRIS. */
    public const MAX_RESUBMIT_ATTEMPTS = 3;

    public const DIRECTORY = 'qris-proofs';

    /**
     * Nama disk fisik untuk disk logis `private` pada profil aktif.
     */
    public static function disk(): string
    {
        return StorageUrl::disk(StorageUrl::PRIVATE);
    }

    /**
     * URL bertanda tangan berumur pendek untuk satu berkas bukti.
     */
    public static function proofUrl(?string $path, ?int $ttlMinutes = null): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $ttlMinutes ??= (int) config(
            'filesystems.signed_url_ttl.private',
            StorageUrl::DEFAULT_TTL_MINUTES,
        );

        return StorageUrl::temporary($path, $ttlMinutes);
    }

    /**
     * Bukti boleh diunggah selama pesanan sudah dikonfirmasi pelanggan
     * (submitted) atau sudah diterima kasir (pending).
     */
    private function isUploadableStatus(OrderStatus $status): bool
    {
        return in_array($status, [OrderStatus::Submitted, OrderStatus::Pending], true);
    }

    /**
     * Draft yang belum memiliki metode pembayaran dapat dikonfirmasi sebagai
     * QRIS dengan mengunggah bukti (commit point QRIS).
     */
    private function isDraftUploadable(Order $order): bool
    {
        return $order->status === OrderStatus::Draft
            && $order->payment_method === null;
    }

    /**
     * Draft (belum dikonfirmasi) atau pesanan QRIS submitted/pending yang belum
     * diterima boleh mengunggah bukti.
     */
    private function isUploadable(Order $order): bool
    {
        if ($this->isDraftUploadable($order)) {
            return true;
        }

        return $order->payment_method === PaymentMethod::Qris
            && $this->isUploadableStatus($order->status)
            && $order->qris_status !== QrisStatus::Accepted;
    }

    public function handle(Request $request, Order $order): JsonResponse
    {
        $request->validate([
            'proof' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if (! $this->isUploadable($order)) {
            $message = $order->payment_method === PaymentMethod::Qris
                && $this->isUploadableStatus($order->status)
                ? 'Pembayaran QRIS sudah diterima.'
                : 'Status pesanan tidak valid.';

            return response()->json(['message' => $message], 409);
        }

        $isDraftSubmission = $order->status === OrderStatus::Draft;

        // Jalur cepat memakai model yang di-bind request; pemeriksaan yang
        // mengikat tetap diulang di dalam transaksi terhadap baris terbaru.
        // Draft selalu memulai dari nol sehingga tidak terkena batas unggah ulang.
        if (! $isDraftSubmission && $order->qris_status !== null && $order->qris_resubmit_attempts >= self::MAX_RESUBMIT_ATTEMPTS) {
            return response()->json([
                'message' => 'Batas pengunggahan ulang bukti QRIS ('.self::MAX_RESUBMIT_ATTEMPTS.' kali) telah tercapai.',
            ], 409);
        }

        $path = $request->file('proof')->store(self::DIRECTORY, self::disk());

        try {
            $proofUrl = self::proofUrl($path);

            // The unit is idempotent: it re-reads the row, applies one guarded
            // update, and never touches the filesystem. BEGIN IMMEDIATE
            // serialises writers; SqliteRetry only retries SQLITE_BUSY.
            $result = SqliteRetry::run(fn (): array => DB::transaction(function () use ($order, $path, $isDraftSubmission): array {
                $fresh = Order::query()->find($order->id);

                if ($fresh === null || ! $this->isUploadable($fresh)) {
                    return [
                        'outcome' => 'conflict',
                        'message' => $fresh !== null && $fresh->qris_status === QrisStatus::Accepted
                            ? 'Pembayaran QRIS sudah diterima.'
                            : 'Status pesanan sudah berubah.',
                        'old_proof' => null,
                        'order_code' => null,
                    ];
                }

                if ($isDraftSubmission) {
                    // Request dibaca sebagai Draft: commit hanya sah bila baris
                    // terbaru masih Draft tanpa metode pembayaran. Perubahan
                    // status bersamaan (mis. sudah dikonfirmasi tunai atau
                    // QRIS) menjadi konflik 409 dan berkas baru dihapus.
                    if ($fresh->status !== OrderStatus::Draft || $fresh->payment_method !== null) {
                        return [
                            'outcome' => 'conflict',
                            'message' => 'Status pesanan sudah berubah.',
                            'old_proof' => null,
                            'order_code' => null,
                        ];
                    }

                    $affected = Order::query()
                        ->whereKey($order->id)
                        ->where('status', OrderStatus::Draft->value)
                        ->whereNull('payment_method')
                        ->update([
                            'status' => OrderStatus::Submitted->value,
                            'payment_method' => PaymentMethod::Qris->value,
                            'qris_status' => QrisStatus::ProofSubmitted->value,
                            'payment_proof' => $path,
                            'rejection_note' => null,
                            'qris_note' => null,
                            'qris_resubmit_attempts' => 0,
                            // Draft -> Submitted memulai TTL penerimaan kasir.
                            'updated_at' => now(),
                        ]);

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
                    'rejection_note' => null,
                    'qris_note' => null,
                    'qris_status' => QrisStatus::ProofSubmitted->value,
                    // Unggah/resubmit bukti tidak memulai ulang TTL penerimaan kasir.
                    'updated_at' => DB::raw('updated_at'),
                ];

                if ($isResubmit) {
                    $updates['qris_resubmit_attempts'] = $attempts + 1;
                }

                $affected = Order::query()
                    ->whereKey($order->id)
                    ->where('payment_method', PaymentMethod::Qris->value)
                    ->whereIn('status', [OrderStatus::Submitted->value, OrderStatus::Pending->value])
                    ->where(function ($query): void {
                        $query->whereNull('qris_status')
                            ->orWhere('qris_status', '!=', QrisStatus::Accepted->value);
                    })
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
            Storage::disk(self::disk())->delete($path);

            throw $e;
        }

        if ($result['outcome'] !== 'ok') {
            Storage::disk(self::disk())->delete($path);

            return response()->json(['message' => $result['message']], 409);
        }

        if ($result['old_proof'] && $result['old_proof'] !== $path) {
            Storage::disk(self::disk())->delete($result['old_proof']);
        }

        return response()->json([
            'message' => $result['message'],
            'order_code' => $result['order_code'],
            'proof_url' => $proofUrl,
        ]);
    }
}
