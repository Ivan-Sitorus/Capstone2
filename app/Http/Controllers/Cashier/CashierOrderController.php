<?php

namespace App\Http\Controllers\Cashier;

use App\Actions\Receivable\Exceptions\ReceivablePaymentException;
use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderProcessingService;
use App\Services\Orders\OrderTransitionException;
use App\Services\ReceivableService;
use App\Services\WhatsAppReceiptService;
use App\Support\Feature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CashierOrderController extends Controller
{
    public function __construct(
        protected OrderProcessingService $orderProcessingService,
    ) {}

    public function show(Order $order): Response
    {
        $order->load(['items.menu', 'cafeTable', 'cashier']);

        return Inertia::render('Cashier/Order/Show', [
            'order' => [
                // `id` hanya untuk key/join internal React; semua URL memakai
                // `public_id` agar cocok dengan route binding.
                'id' => $order->id,
                'public_id' => $order->public_id,
                'order_code' => $order->order_code,
                'status' => $order->status,
                'total_amount' => $order->total_amount,
                'customer_name' => $order->customer_name,
                'phone' => $order->phone,
                'payment_method' => $order->payment_method,
                'payment_proof_url' => $order->payment_proof_url,
                'rejection_note' => $order->rejection_note,
                'qris_note' => $order->qris_note,
                'qris_status' => $order->qris_status,
                'created_at' => $order->created_at->toISOString(),
                'cashier_name' => $order->cashier?->name,
                'table_number' => $order->cafeTable?->table_number,
                'items' => $order->items->map(fn ($i) => [
                    'id' => $i->id,
                    'name' => $i->menu?->name,
                    'unit_price' => $i->unit_price,
                    'quantity' => $i->quantity,
                    'subtotal' => $i->subtotal,
                ]),
            ],
        ]);
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:255']);

        try {
            $this->orderProcessingService->cancel($order, $validated['reason'] ?? null);
        } catch (OrderTransitionException $e) {
            return $this->transitionFailure($e);
        }

        return response()->json(['message' => 'Pesanan dibatalkan.']);
    }

    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        // `pending` hanya sah dari submitted (kasir menerima pesanan); peta
        // transisi di OrderStateMachine yang menolak semua asal lain.
        $validated = $request->validate(['status' => 'required|string|in:pending,processing,completed']);

        try {
            $this->orderProcessingService->transition(
                $order,
                OrderStatus::from($validated['status']),
            );
        } catch (OrderTransitionException $e) {
            return $this->transitionFailure($e);
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => 'Gagal memproses pesanan: '.$e->getMessage()], 500);
        }

        return response()->json(['message' => 'Status diperbarui.']);
    }

    public function confirmPayment(Request $request, Order $order, ReceivableService $receivableService): JsonResponse
    {
        if ($order->payment_method !== PaymentMethod::PayLater) {
            return response()->json(['message' => 'Pesanan ini bukan piutang.'], 409);
        }

        if ($order->status === OrderStatus::Cancelled) {
            return response()->json([
                'message' => 'Pesanan sudah dibatalkan dan tidak dapat menerima pembayaran.',
            ], 409);
        }

        if ($order->is_paid) {
            return response()->json(['message' => 'Piutang ini sudah lunas.'], 409);
        }

        $request->validate(['payment_method' => 'required|in:cash,qris,transfer']);

        try {
            $receivableService->recordPayment($order, [
                'amount' => $order->remaining_amount,
                'payment_method' => $request->payment_method,
                'payment_date' => now(),
                'note' => 'Pelunasan dari Pesanan Aktif',
            ], $request->user());
        } catch (ValidationException $e) {
            $status = $e instanceof ReceivablePaymentException && $e->status === 409 ? 409 : 422;

            return response()->json([
                'message' => collect($e->errors())->flatten()->first(),
            ], $status);
        }

        return response()->json(['message' => 'Pembayaran dikonfirmasi.']);
    }

    public function confirmCash(Order $order): JsonResponse|RedirectResponse
    {
        try {
            return response()->json($this->orderProcessingService->confirmCash($order));
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (OrderTransitionException $e) {
            return $this->transitionFailure($e);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Satu pintu penerimaan QRIS:
     * - bukti sudah diunggah -> terima bukti, hapus file privat;
     * - belum ada bukti (pelanggan melewati) -> terima dengan catatan audit.
     */
    public function acceptQrisProof(Order $order): JsonResponse|RedirectResponse
    {
        // Saat fitur bukti QRIS dimatikan, penerimaan bukti ditutup. Penerimaan
        // tanpa bukti tetap dibuka agar pembayaran QRIS tidak ikut mati.
        if ($order->qris_status === QrisStatus::ProofSubmitted && ! Feature::enabled('qris_proof')) {
            abort(404);
        }

        try {
            $this->orderProcessingService->acceptQris($order);

            return response()->json(['message' => 'Pembayaran QRIS diterima. Pesanan menunggu diproses.']);
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (OrderTransitionException $e) {
            return $this->transitionFailure($e);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function rejectQrisProof(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        try {
            $this->orderProcessingService->rejectQrisProof($order, $validated['reason']);
        } catch (OrderTransitionException $e) {
            return $this->transitionFailure($e);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Bukti QRIS ditolak.']);
    }

    /**
     * Sajikan bukti dari disk privat lewat URL bertanda tangan berumur pendek.
     *
     * Disk mengikuti pemetaan profil yang dipakai saat unggah (`private` di
     * vps/android, `private-s3` di vercel); jangan pernah memakai `path()` di
     * disk S3. `response()` melakukan streaming dari driver apa pun.
     */
    public function showQrisProof(Order $order): StreamedResponse
    {
        if (! $order->payment_proof) {
            abort(404);
        }

        $disk = Storage::disk(UploadQrisProofAction::disk());

        if (! $disk->exists($order->payment_proof)) {
            abort(404);
        }

        return $disk->response($order->payment_proof, basename($order->payment_proof));
    }

    public function whatsappLink(Request $request, Order $order, WhatsAppReceiptService $waService): JsonResponse
    {
        $request->validate([
            'phone' => 'required|string',
        ]);

        try {
            $waLink = $waService->buildWaMeLink($order, $request->phone);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['wa_link' => $waLink]);
    }

    /**
     * Pemetaan satu-satunya exception domain transisi ke HTTP: payload/metode
     * yang tidak cocok menjadi 422, bentrok state (termasuk kalah balapan
     * conditional update) menjadi 409.
     */
    private function transitionFailure(OrderTransitionException $exception): JsonResponse
    {
        return response()->json(
            ['message' => $exception->getMessage()],
            $exception->isUnprocessable() ? 422 : 409,
        );
    }
}
