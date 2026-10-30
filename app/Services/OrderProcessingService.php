<?php

namespace App\Services;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Services\Stock\StockReservationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Transisi status pesanan kasir: proses, selesai, batal, dan keputusan bukti QRIS.
 *
 * Transaction: yes (setiap method penulisan membuka transaksi sendiri).
 * Side effects: orders, stock_movements, ingredient_batches, stock_reservations, local disk qris-proofs.
 * Caller: CashierOrderController.
 */
class OrderProcessingService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected StockReservationService $stockReservations,
    ) {}

    public function processOrder(Order $order, PaymentMethod $method): array
    {
        if ($order->status !== OrderStatus::Pending) {
            throw new \RuntimeException('Status pesanan tidak valid.');
        }
        if ($order->payment_method !== $method) {
            throw new \RuntimeException('Metode pembayaran tidak sesuai.');
        }

        $updated = $this->startProcessing($order);

        if (! $updated) {
            throw new \RuntimeException('Pesanan sudah diproses oleh kasir lain.');
        }

        return ['message' => 'Pesanan diproses.'];
    }

    public function confirmCash(Order $order): array
    {
        return $this->processOrder($order, PaymentMethod::Cash);
    }

    /**
     * Pindahkan pesanan pending ke processing dan potong stok sekali.
     *
     * Transaction: yes (conditional update + stock deduction + reservation
     * consumption).
     * Side effects: orders, stock movements, ingredient batches,
     * stock_reservations.
     * Caller: processOrder, CashierOrderController.
     */
    public function startProcessing(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            // Update bersyarat: hanya kasir yang bacaannya masih cocok dengan
            // status tersimpan yang boleh memindahkan pesanan ke diproses. Kasir
            // bersamaan mendapat 0 baris terpengaruh dan ditolak oleh pemanggil.
            $affected = Order::whereKey($order->id)
                ->where('status', OrderStatus::Pending->value)
                ->update([
                    'status' => OrderStatus::Processing,
                    'cashier_id' => Auth::id(),
                    'processed_at' => now(),
                ]);

            if ($affected === 0) {
                return false;
            }

            $this->inventoryService->processSaleForOrder($order->refresh());
            // Reservation QR dikonversi menjadi pemotongan batch pada saat yang
            // sama; baris reservation tidak lagi dihitung sebagai hold.
            $this->stockReservations->consumeForOrder($order);

            return true;
        });
    }

    /**
     * Tandai pesanan processing sebagai selesai.
     *
     * Transaction: yes (conditional update).
     * Side effects: orders.
     * Caller: CashierOrderController.
     */
    public function completeProcessing(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            return Order::whereKey($order->id)
                ->where('status', OrderStatus::Processing->value)
                ->update([
                    'status' => OrderStatus::Completed->value,
                    'cashier_id' => Auth::id(),
                    'completed_at' => now(),
                ]) > 0;
        });
    }

    /**
     * Batalkan pesanan yang belum selesai dan lepas reservation aktifnya.
     *
     * Transaction: yes (conditional update + reservation release).
     * Side effects: orders, stock_reservations.
     * Caller: CashierOrderController.
     */
    public function cancel(Order $order, ?string $reason): bool
    {
        return DB::transaction(function () use ($order, $reason) {
            $affected = Order::whereKey($order->id)
                ->where('status', $order->status->value)
                ->update([
                    'status' => OrderStatus::Cancelled->value,
                    'rejection_note' => $reason,
                    'cashier_id' => Auth::id(),
                    'cancelled_at' => now(),
                ]);

            if ($affected === 0) {
                return false;
            }

            $this->stockReservations->releaseForOrder($order, 'cancelled');

            return true;
        });
    }

    /**
     * Tolak bukti QRIS. Status berakhir di Rejected; pelanggan boleh mengunggah
     * ulang sampai batas 3 kali, lalu kasir memutuskan lagi.
     */
    public function rejectQrisProof(Order $order, ?string $reason): void
    {
        $proofPath = $order->payment_proof;

        DB::transaction(function () use ($order, $reason) {
            $affected = Order::whereKey($order->id)
                ->where('status', OrderStatus::Pending->value)
                ->where('qris_status', QrisStatus::ProofSubmitted->value)
                ->update([
                    'qris_status' => QrisStatus::Rejected->value,
                    'payment_proof' => null,
                    'rejection_note' => $reason,
                ]);

            if ($affected === 0) {
                throw new \RuntimeException('Bukti QRIS sudah diproses oleh kasir lain.');
            }
        });

        if ($proofPath) {
            Storage::disk(UploadQrisProofAction::DISK)->delete($proofPath);
        }
    }

    /**
     * Terima bukti yang sudah diunggah dan lanjutkan pesanan ke dapur.
     */
    public function acceptQrisProof(Order $order): void
    {
        $proofPath = $order->payment_proof;

        DB::transaction(function () use ($order) {
            $affected = Order::whereKey($order->id)
                ->where('status', OrderStatus::Pending->value)
                ->where('qris_status', QrisStatus::ProofSubmitted->value)
                ->update([
                    'qris_status' => QrisStatus::Accepted->value,
                    'status' => OrderStatus::Processing->value,
                    'cashier_id' => Auth::id(),
                    'payment_proof' => null,
                    'processed_at' => now(),
                ]);

            if ($affected === 0) {
                throw new \RuntimeException('Bukti QRIS sudah diproses oleh kasir lain.');
            }

            $this->inventoryService->processSaleForOrder($order->refresh());
            // Reservation QR dikonversi menjadi pemotongan batch pada saat yang
            // sama; baris reservation tidak lagi dihitung sebagai hold.
            $this->stockReservations->consumeForOrder($order);
        });

        if ($proofPath) {
            Storage::disk(UploadQrisProofAction::DISK)->delete($proofPath);
        }
    }

    /**
     * Terima pembayaran QRIS tanpa bukti (pelanggan memilih melewati unggahan)
     * dan simpan catatan audit yang eksplisit.
     */
    public function acceptQrisWithoutProof(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $affected = Order::whereKey($order->id)
                ->where('status', OrderStatus::Pending->value)
                ->where('payment_method', PaymentMethod::Qris->value)
                ->whereNull('payment_proof')
                ->update([
                    'qris_status' => QrisStatus::Accepted->value,
                    'status' => OrderStatus::Processing->value,
                    'cashier_id' => Auth::id(),
                    'qris_note' => 'diterima tanpa bukti',
                    'processed_at' => now(),
                ]);

            if ($affected === 0) {
                throw new \RuntimeException('Pesanan sudah diproses oleh kasir lain.');
            }

            $this->inventoryService->processSaleForOrder($order->refresh());
            // Reservation QR dikonversi menjadi pemotongan batch pada saat yang
            // sama; baris reservation tidak lagi dihitung sebagai hold.
            $this->stockReservations->consumeForOrder($order);
        });
    }
}
