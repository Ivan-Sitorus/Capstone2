<?php

namespace App\Services\Orders;

use App\Actions\Receivable\ReceivableLedger;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Services\InventoryService;
use App\Services\Stock\StockReservationService;
use App\Support\Database\SqliteRetry;
use App\Support\StorageUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Satu-satunya pemilik transisi status pesanan dan efek sampingnya.
 *
 * Peta transisi, guard konkurensi (conditional update), audit kasir, potong
 * stok, konsumsi/lepas reservation, dan pembersihan bukti QRIS berada di satu
 * tempat. Controller hanya memanggil use case lalu memetakan exception domain
 * ke HTTP; tidak ada Request/Response di layer ini.
 *
 * Transaction: setiap transisi menulis order dan (bila relevan) stok dalam
 * satu transaksi. Conditional update `WHERE status = <status yang dibaca>`
 * membuat dua kasir yang berlomba hanya menghasilkan satu pemenang; yang kalah
 * mendapat conflict. InventoryService sendiri idempoten lewat pengecekan
 * stock_movements, sehingga transisi yang sama tidak memotong stok dua kali.
 *
 * Side effects: orders, stock_movements, ingredient_batches,
 * stock_reservations, disk privat qris-proofs.
 * Caller: OrderProcessingService, ReceivableService (payment status projection).
 */
final class OrderStateMachine
{
    /**
     * Peta transisi fulfillment yang boleh dipicu aksi kasir/pelanggan.
     *
     * Penyelesaian piutang (unpaid -> completed) dan pembalikan void
     * (completed -> unpaid) tidak lewat peta ini karena dipicu ledger
     * order_payments, bukan aksi status kasir; keduanya diproyeksikan oleh
     * syncPayLaterStatus().
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'draft' => ['submitted', 'cancelled'],
        'submitted' => ['pending', 'cancelled'],
        'pending' => ['processing', 'cancelled'],
        'processing' => ['completed', 'cancelled'],
        'unpaid' => ['cancelled', 'completed'],
        'completed' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly StockReservationService $stockReservations,
    ) {}

    /**
     * @return list<OrderStatus>
     */
    public function allowedTransitions(OrderStatus $from): array
    {
        return array_map(
            static fn (string $status): OrderStatus => OrderStatus::from($status),
            self::TRANSITIONS[$from->value] ?? [],
        );
    }

    public function canTransition(OrderStatus $from, OrderStatus $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true);
    }

    /**
     * @throws OrderTransitionException
     */
    public function assertTransition(OrderStatus $from, OrderStatus $to): void
    {
        if (! $this->canTransition($from, $to)) {
            throw OrderTransitionException::invalidTransition();
        }
    }

    /**
     * Submitted -> Pending: kasir menerima pesanan pelanggan tunai.
     *
     * Hanya pesanan tunai yang boleh melalui penerimaan generik; QRIS wajib
     * memakai acceptQris() agar status QRIS tidak dapat dilewati. Conditional
     * update `WHERE status = submitted AND payment_method = cash AND updated_at
     * > cutoff` menjaga lost update dan menolak order yang sudah melewati TTL
     * penerimaan meski reaper belum berjalan.
     *
     * @throws OrderTransitionException
     */
    public function acceptSubmitted(Order $order, ?int $cashierId = null): void
    {
        if ($order->status !== OrderStatus::Submitted) {
            throw OrderTransitionException::invalidStatus();
        }

        if ($order->payment_method !== PaymentMethod::Cash) {
            throw OrderTransitionException::qrisAcceptanceRequired();
        }

        $this->assertTransition($order->status, OrderStatus::Pending);

        $cutoff = SubmittedOrderReaper::cutoff();

        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $cashierId, $cutoff): void {
            $affected = Order::query()
                ->whereKey($order->id)
                ->where('status', OrderStatus::Submitted->value)
                ->where('payment_method', PaymentMethod::Cash->value)
                ->where('updated_at', '>', $cutoff)
                ->update([
                    'status' => OrderStatus::Pending->value,
                    'cashier_id' => $cashierId,
                ]);

            if ($affected === 0) {
                $current = Order::query()->whereKey($order->getKey())->first();

                if ($current !== null
                    && $current->status === OrderStatus::Submitted
                    && $current->payment_method === PaymentMethod::Cash
                    && $current->updated_at !== null
                    && $current->updated_at->lessThanOrEqualTo($cutoff)) {
                    throw OrderTransitionException::expired();
                }

                throw OrderTransitionException::alreadyAccepted();
            }
        }, 1));
    }

    /**
     * Pending -> Processing: potong stok dan konsumsi reservation sekali.
     *
     * @throws OrderTransitionException
     */
    public function startProcessing(
        Order $order,
        ?PaymentMethod $expectedMethod = null,
        ?int $cashierId = null,
    ): void {
        if ($order->status !== OrderStatus::Pending) {
            throw OrderTransitionException::invalidStatus();
        }

        // Pemanggil generik (endpoint status kasir) tidak menyebut metode.
        // QRIS hanya boleh masuk processing setelah diterima (qris_status
        // accepted); selain itu default tunai tetap menolak jalur pintas.
        $expectedMethod ??= ($order->payment_method === PaymentMethod::Qris
            && $order->qris_status === QrisStatus::Accepted)
                ? PaymentMethod::Qris
                : PaymentMethod::Cash;

        if ($order->payment_method !== $expectedMethod) {
            throw OrderTransitionException::paymentMethodMismatch();
        }

        $this->assertTransition($order->status, OrderStatus::Processing);

        $conditions = ['payment_method' => $expectedMethod->value];

        if ($expectedMethod === PaymentMethod::Qris) {
            $conditions['qris_status'] = QrisStatus::Accepted->value;
        }

        $this->moveToProcessing(
            $order,
            $cashierId,
            $conditions,
            [],
            OrderTransitionException::alreadyProcessed(),
        );
    }

    /**
     * Processing -> Completed, atau Unpaid -> Completed bila piutang sudah lunas.
     *
     * @throws OrderTransitionException
     */
    public function complete(Order $order, ?int $cashierId = null): void
    {
        if (! $this->canTransition($order->status, OrderStatus::Completed)) {
            throw OrderTransitionException::invalidTransition();
        }

        // Guard lunas ikut di dalam conditional update: model yang dibaca
        // sebelum pembayaran di-void tidak boleh membuat pesanan selesai tanpa
        // saldo aktif. `where` agregat inilah precheck yang otoritatif.
        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $cashierId): void {
            $query = Order::query()
                ->whereKey($order->id)
                ->where('status', $order->status->value);

            if ($order->payment_method === PaymentMethod::PayLater) {
                $query->whereRaw(ReceivableLedger::paidAmountSql().' >= orders.total_amount');
            }

            $affected = $query->update([
                'status' => OrderStatus::Completed->value,
                'cashier_id' => $cashierId,
                'completed_at' => now(),
            ]);

            if ($affected === 0) {
                throw $this->completionConflict($order);
            }
        }, 1));
    }

    /**
     * Batalkan pesanan yang belum selesai dan lepas reservation aktifnya.
     *
     * @throws OrderTransitionException
     */
    public function cancel(Order $order, ?string $reason, ?int $cashierId = null): void
    {
        if (! $this->canTransition($order->status, OrderStatus::Cancelled)) {
            throw OrderTransitionException::cannotCancel();
        }

        // Pembayaran aktif adalah kondisi `where`, bukan pembacaan
        // `paid_amount` sebelum transaksi: relasi orderPayments yang sudah
        // dimuat bisa basi, dan pembayaran bisa masuk di antara baca dan tulis.
        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $reason, $cashierId): void {
            $affected = Order::query()
                ->whereKey($order->id)
                ->where('status', $order->status->value)
                ->whereRaw(ReceivableLedger::paidAmountSql().' = 0')
                ->update([
                    'status' => OrderStatus::Cancelled->value,
                    'rejection_note' => $reason,
                    'cashier_id' => $cashierId,
                    'cancelled_at' => now(),
                ]);

            if ($affected === 0) {
                throw $this->cancellationConflict($order);
            }

            $this->stockReservations->releaseForOrder($order, 'cancelled');
        }, 1));
    }

    /**
     * Satu pintu penerimaan QRIS: bukti terkirim atau diterima tanpa bukti.
     *
     * Menerima QRIS membawa pesanan submitted/pending ke status Pending
     * dengan qris_status Accepted. Pemrosesan ke dapur tetap lewat langkah
     * terpisah startProcessing().
     *
     * @throws OrderTransitionException
     */
    public function acceptQris(Order $order, ?int $cashierId = null): void
    {
        $this->assertAcceptableQris($order);

        if ($order->qris_status === QrisStatus::ProofSubmitted) {
            $this->acceptQrisProof($order, $cashierId);

            return;
        }

        if ($order->qris_status === null && $order->payment_proof === null) {
            $this->acceptQrisWithoutProof($order, $cashierId);

            return;
        }

        throw OrderTransitionException::qrisNotInReview();
    }

    /**
     * Terima bukti QRIS yang sudah diunggah dan tandai pembayaran diterima.
     *
     * @throws OrderTransitionException
     */
    public function acceptQrisProof(Order $order, ?int $cashierId = null): void
    {
        $this->assertAcceptableQris($order);

        if ($order->qris_status !== QrisStatus::ProofSubmitted) {
            throw OrderTransitionException::qrisNotInReview();
        }

        $proofPath = $order->payment_proof;

        $this->moveToPendingAfterQrisAcceptance(
            $order,
            $cashierId,
            [
                'qris_status' => QrisStatus::ProofSubmitted->value,
                'payment_proof' => $proofPath,
            ],
            [
                'qris_status' => QrisStatus::Accepted->value,
                'payment_proof' => null,
            ],
            OrderTransitionException::qrisAlreadyHandled(),
        );

        // Berkas hanya dihapus setelah transaksi commit; kegagalan transaksi
        // tidak boleh menghilangkan bukti yang masih menjadi rujukan kasir.
        $this->deleteProof($proofPath);
    }

    /**
     * Terima QRIS tanpa bukti (pelanggan melewati unggahan) dengan catatan audit.
     *
     * @throws OrderTransitionException
     */
    public function acceptQrisWithoutProof(Order $order, ?int $cashierId = null): void
    {
        $this->assertAcceptableQris($order);

        if ($order->qris_status !== null || $order->payment_proof !== null) {
            throw OrderTransitionException::qrisNotInReview();
        }

        $this->moveToPendingAfterQrisAcceptance(
            $order,
            $cashierId,
            [
                'payment_method' => PaymentMethod::Qris->value,
                'qris_status' => null,
                'payment_proof' => null,
            ],
            [
                'qris_status' => QrisStatus::Accepted->value,
                'qris_note' => 'diterima tanpa bukti',
            ],
            OrderTransitionException::alreadyProcessed(),
        );
    }

    /**
     * Tolak bukti QRIS. Status berakhir di Rejected; pelanggan boleh
     * mengunggah ulang sampai batas percobaan, lalu kasir memutuskan lagi.
     * Berlaku untuk pesanan submitted maupun pending.
     *
     * @throws OrderTransitionException
     */
    public function rejectQrisProof(Order $order, ?string $reason): void
    {
        if ($order->qris_status !== QrisStatus::ProofSubmitted
            || ! in_array($order->status, [OrderStatus::Submitted, OrderStatus::Pending], true)) {
            throw OrderTransitionException::qrisNotInReview();
        }

        $proofPath = $order->payment_proof;

        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $reason, $proofPath): void {
            $affected = Order::query()
                ->whereKey($order->id)
                ->whereIn('status', [OrderStatus::Submitted->value, OrderStatus::Pending->value])
                ->where('qris_status', QrisStatus::ProofSubmitted->value)
                ->where('payment_proof', $proofPath)
                ->update([
                    'qris_status' => QrisStatus::Rejected->value,
                    'payment_proof' => null,
                    'rejection_note' => $reason,
                    // Penolakan bukti tidak memulai ulang TTL penerimaan kasir.
                    'updated_at' => DB::raw('updated_at'),
                ]);

            if ($affected === 0) {
                throw OrderTransitionException::qrisAlreadyHandled();
            }
        }, 1));

        $this->deleteProof($proofPath);
    }

    /**
     * Proyeksi status pesanan bayar-nanti dari ledger pembayaran.
     *
     * Dipanggil model setelah pembayaran dibuat/di-void. Status cancelled
     * tidak pernah diubah agar pembayaran lama yang belum di-void tidak
     * menghidupkan kembali pesanan yang sudah dibatalkan.
     *
     * @throws RuntimeException saat total pembayaran melebihi total pesanan
     */
    public static function syncPayLaterStatus(Order $order): void
    {
        if ($order->payment_method !== PaymentMethod::PayLater) {
            return;
        }

        if ($order->status === OrderStatus::Cancelled) {
            return;
        }

        $order->load('orderPayments');

        $totalPaid = (float) $order->orderPayments->whereNull('voided_at')->sum('amount');

        if ($totalPaid > (float) $order->total_amount) {
            throw new RuntimeException('Total pembayaran melebihi harga pesanan.');
        }

        $status = self::statusForPayment((int) $order->total_amount, $totalPaid);

        if ($order->status === $status) {
            return;
        }

        $order->status = $status;
        $order->completed_at = $status === OrderStatus::Completed ? now() : null;
        $order->saveQuietly();
    }

    /**
     * Satu-satunya aturan pemetaan nominal pembayaran ke status pesanan.
     */
    public static function statusForPayment(int $totalAmount, float $totalPaid): OrderStatus
    {
        return $totalPaid >= (float) $totalAmount
            ? OrderStatus::Completed
            : OrderStatus::Unpaid;
    }

    /**
     * Submitted/Pending -> Pending dengan pembayaran QRIS diterima.
     *
     * @param  array<string, scalar|null>  $conditions
     * @param  array<string, scalar|null>  $attributes
     *
     * @throws OrderTransitionException
     */
    private function moveToPendingAfterQrisAcceptance(
        Order $order,
        ?int $cashierId,
        array $conditions,
        array $attributes,
        OrderTransitionException $conflict,
    ): void {
        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $cashierId, $conditions, $attributes, $conflict): void {
            $cutoff = SubmittedOrderReaper::cutoff();

            $query = Order::query()
                ->whereKey($order->id)
                ->where(function ($query) use ($cutoff): void {
                    $query->where('status', OrderStatus::Pending->value)
                        ->orWhere(function ($submitted) use ($cutoff): void {
                            $submitted->where('status', OrderStatus::Submitted->value)
                                ->where('updated_at', '>', $cutoff);
                        });
                });

            foreach ($conditions as $column => $value) {
                $query->where($column, $value);
            }

            $affected = $query->update(array_merge([
                'status' => OrderStatus::Pending->value,
                'cashier_id' => $cashierId,
            ], $attributes));

            if ($affected === 0) {
                $current = Order::query()->whereKey($order->getKey())->first();

                if ($current !== null
                    && $current->status === OrderStatus::Submitted
                    && ($current->updated_at === null || $current->updated_at->lessThanOrEqualTo($cutoff))) {
                    throw OrderTransitionException::expired();
                }

                throw $conflict;
            }
        }, 1));
    }

    /**
     * Pending -> Processing lewat satu urutan efek samping yang sama untuk
     * tunai, QRIS dengan bukti, dan QRIS tanpa bukti.
     *
     * @param  array<string, scalar|null>  $conditions
     * @param  array<string, scalar|null>  $attributes
     *
     * @throws OrderTransitionException
     */
    private function moveToProcessing(
        Order $order,
        ?int $cashierId,
        array $conditions,
        array $attributes,
        OrderTransitionException $conflict,
    ): void {
        SqliteRetry::run(fn () => DB::transaction(function () use ($order, $cashierId, $conditions, $attributes, $conflict): void {
            $query = Order::query()
                ->whereKey($order->id)
                ->where('status', OrderStatus::Pending->value);

            foreach ($conditions as $column => $value) {
                $query->where($column, $value);
            }

            $affected = $query->update(array_merge([
                'status' => OrderStatus::Processing->value,
                'cashier_id' => $cashierId,
                'processed_at' => now(),
            ], $attributes));

            if ($affected === 0) {
                throw $conflict;
            }

            // InventoryService memeriksa stock_movements sebelum memotong,
            // sehingga replay setelah transaksi sukses tidak menambah potongan
            // kedua. Reservation dikonsumsi di transaksi yang sama agar hold
            // tidak dihitung lagi sebagai stok tersedia.
            $this->inventoryService->processSaleForOrder($order->refresh());
            $this->stockReservations->consumeForOrder($order);
        }, 1));
    }

    /**
     * Alasan 0 baris pada complete(): status berubah lebih dulu, atau saldo
     * aktif tidak lagi menutup total. Baca ulang untuk memilih exception yang
     * sesuai tanpa mempercayai snapshot pemanggil.
     */
    private function completionConflict(Order $order): OrderTransitionException
    {
        $current = Order::query()->whereKey($order->getKey())->first();

        if ($current !== null
            && $current->status === $order->status
            && $order->payment_method === PaymentMethod::PayLater
            && ! $current->is_paid) {
            return OrderTransitionException::unpaid();
        }

        return OrderTransitionException::alreadyProcessed();
    }

    /**
     * Alasan 0 baris pada cancel(): status berubah lebih dulu, atau pembayaran
     * aktif sudah masuk. Baca ulang status agar pesan 409 tepat.
     */
    private function cancellationConflict(Order $order): OrderTransitionException
    {
        $current = Order::query()->whereKey($order->getKey())->first();

        if ($current !== null && $current->status === $order->status) {
            return OrderTransitionException::payLaterHasPayment();
        }

        return OrderTransitionException::alreadyProcessed();
    }

    /**
     * @throws OrderTransitionException
     */
    private function assertAcceptableQris(Order $order): void
    {
        if ($order->payment_method !== PaymentMethod::Qris
            || ! in_array($order->status, [OrderStatus::Submitted, OrderStatus::Pending], true)) {
            throw OrderTransitionException::invalidStatus();
        }
    }

    private function deleteProof(?string $proofPath): void
    {
        if ($proofPath === null || $proofPath === '') {
            return;
        }

        Storage::disk(StorageUrl::disk(StorageUrl::PRIVATE))->delete($proofPath);
    }
}
