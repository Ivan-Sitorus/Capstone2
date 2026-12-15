<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\OrderTransitionException;
use Illuminate\Support\Facades\Auth;

/**
 * Use case transisi status pesanan kasir: proses, selesai, batal, dan
 * keputusan bukti QRIS.
 *
 * Seluruh peta transisi, guard konkurensi, audit, dan efek samping stok/QRIS
 * dimiliki OrderStateMachine. Service ini hanya menjadi batas use case agar
 * controller tidak perlu tahu detail domain (dan tetap bisa dipakai CLI/test
 * tanpa HTTP).
 *
 * Transaction: didelegasikan ke OrderStateMachine.
 * Side effects: lihat OrderStateMachine.
 * Caller: CashierOrderController, tests/CLI order use cases.
 */
class OrderProcessingService
{
    public function __construct(
        protected OrderStateMachine $stateMachine,
    ) {}

    public function processOrder(Order $order, PaymentMethod $method): array
    {
        $this->stateMachine->startProcessing($order, $method, Auth::id());

        return ['message' => 'Pesanan diproses.'];
    }

    public function confirmCash(Order $order): array
    {
        return $this->processOrder($order, PaymentMethod::Cash);
    }

    /**
     * Pindahkan pesanan pending ke processing dan potong stok sekali.
     *
     * @throws OrderTransitionException
     */
    public function startProcessing(Order $order): bool
    {
        $this->stateMachine->startProcessing($order, null, Auth::id());

        return true;
    }

    /**
     * Tandai pesanan processing sebagai selesai.
     *
     * @throws OrderTransitionException
     */
    public function completeProcessing(Order $order): bool
    {
        $this->stateMachine->complete($order, Auth::id());

        return true;
    }

    /**
     * Transisi generik dari endpoint status kasir (pending/processing/completed).
     *
     * `pending` hanya dapat dituju dari `submitted` dan berarti kasir menerima
     * pesanan; `processing` tetap khusus pesanan pending.
     *
     * @throws OrderTransitionException
     */
    public function transition(Order $order, OrderStatus $target): void
    {
        $this->stateMachine->assertTransition($order->status, $target);

        match ($target) {
            OrderStatus::Pending => $this->stateMachine->acceptSubmitted($order, Auth::id()),
            OrderStatus::Processing => $this->stateMachine->startProcessing($order, null, Auth::id()),
            OrderStatus::Completed => $this->stateMachine->complete($order, Auth::id()),
            default => throw OrderTransitionException::invalidTransition(),
        };
    }

    /**
     * Batalkan pesanan yang belum selesai dan lepas reservation aktifnya.
     *
     * @throws OrderTransitionException
     */
    public function cancel(Order $order, ?string $reason): bool
    {
        $this->stateMachine->cancel($order, $reason, Auth::id());

        return true;
    }

    /**
     * Terima QRIS, baik dengan bukti yang sudah diunggah maupun tanpa bukti.
     *
     * @throws OrderTransitionException
     */
    public function acceptQris(Order $order): void
    {
        $this->stateMachine->acceptQris($order, Auth::id());
    }

    /**
     * @throws OrderTransitionException
     */
    public function acceptQrisProof(Order $order): void
    {
        $this->stateMachine->acceptQrisProof($order, Auth::id());
    }

    /**
     * @throws OrderTransitionException
     */
    public function acceptQrisWithoutProof(Order $order): void
    {
        $this->stateMachine->acceptQrisWithoutProof($order, Auth::id());
    }

    /**
     * @throws OrderTransitionException
     */
    public function rejectQrisProof(Order $order, ?string $reason): void
    {
        $this->stateMachine->rejectQrisProof($order, $reason);
    }
}
