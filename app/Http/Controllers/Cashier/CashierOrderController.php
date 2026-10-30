<?php

namespace App\Http\Controllers\Cashier;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\InventoryService;
use App\Services\OrderProcessingService;
use App\Services\ReceivableService;
use App\Support\Feature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CashierOrderController extends Controller
{
    public function __construct(
        protected OrderProcessingService $orderProcessingService
    ) {}

    public function show(Order $order): Response
    {
        $order->load(['items.menu', 'cafeTable', 'cashier']);

        return Inertia::render('Cashier/Order/Show', [
            'order' => [
                'id' => $order->id,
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
        if (in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled])) {
            return response()->json(['message' => 'Pesanan ini tidak dapat dibatalkan.'], 409);
        }

        $request->validate(['reason' => 'nullable|string|max:255']);

        // Pesanan utang yang sudah menerima pembayaran tidak boleh dibatalkan
        // kasir: uang sudah masuk dan hanya admin yang dapat melakukan void.
        if ($order->payment_method === PaymentMethod::PayLater && $order->paid_amount > 0) {
            return response()->json([
                'message' => 'Piutang ini sudah memiliki pembayaran. Hubungi admin untuk void pembayaran.',
            ], 409);
        }

        // Update bersyarat berdasarkan status yang baru dibaca: jika kasir lain
        // memproses pesanan di antaranya, update ini mengenai 0 baris dan kita
        // menolak membatalkan pesanan yang sudah mulai disiapkan.
        $affected = Order::whereKey($order->id)
            ->where('status', $order->status->value)
            ->update([
                'status' => OrderStatus::Cancelled->value,
                'rejection_note' => $request->reason,
                'cashier_id' => Auth::id(),
                'cancelled_at' => now(),
            ]);

        if ($affected === 0) {
            return response()->json(['message' => 'Pesanan sudah diproses oleh kasir lain.'], 409);
        }

        return response()->json(['message' => 'Pesanan dibatalkan.']);
    }

    public function updateStatus(Request $request, Order $order, InventoryService $inventoryService): JsonResponse
    {
        $request->validate(['status' => 'required|string|in:processing,completed']);

        $currentStatus = $order->status->value;

        $validTransitions = [
            OrderStatus::Pending->value => OrderStatus::Processing->value,
            OrderStatus::Processing->value => OrderStatus::Completed->value,
        ];

        $allowed = $validTransitions[$currentStatus] ?? null;
        if (! $allowed || $allowed !== $request->status) {
            return response()->json(['message' => 'Transisi status tidak valid.'], 409);
        }

        if ($request->status === OrderStatus::Completed->value && $order->payment_method === PaymentMethod::PayLater) {
            return response()->json(['message' => 'Pesanan belum lunas. Konfirmasi pembayaran terlebih dahulu.'], 409);
        }

        if ($request->status === OrderStatus::Processing->value) {
            $order->load('items.menu');
            $items = $order->items->map(fn ($i) => ['menu_id' => $i->menu_id, 'quantity' => $i->quantity])->toArray();
            $fulfillment = $inventoryService->canFulfillOrder($items);

            if (! $fulfillment['can_fulfill']) {
                $first = $fulfillment['insufficient_ingredients'][0];
                $name = $first['ingredient_name'] ?? $first['menu_name'] ?? 'item';

                return response()->json(['message' => "Stok '{$name}' tidak mencukupi."], 409);
            }
        }

        try {
            $updated = DB::transaction(function () use ($request, $order, $inventoryService, $currentStatus) {
                $data = ['status' => $request->status, 'cashier_id' => Auth::id()];

                if ($request->status === OrderStatus::Processing->value) {
                    $data['processed_at'] = now();
                } elseif ($request->status === OrderStatus::Completed->value) {
                    $data['completed_at'] = now();
                }

                // Transisi terjaga: hanya update bila status tersimpan masih
                // sama dengan yang dibaca kasir ini. Kasir kedua yang berlomba
                // pada pesanan pending yang sama mendapat 0 baris dan ditolak di bawah.
                $affected = Order::whereKey($order->id)
                    ->where('status', $currentStatus)
                    ->update($data);

                if ($affected === 0) {
                    return false;
                }

                if ($request->status === OrderStatus::Processing->value) {
                    $inventoryService->processSaleForOrder($order->refresh());
                }

                return true;
            });
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => 'Gagal memproses pesanan: '.$e->getMessage()], 500);
        }

        if (! $updated) {
            return response()->json(['message' => 'Pesanan sudah diproses oleh kasir lain.'], 409);
        }

        return response()->json(['message' => 'Status diperbarui.']);
    }

    public function confirmPayment(Request $request, Order $order, ReceivableService $receivableService): JsonResponse
    {
        if ($order->payment_method !== PaymentMethod::PayLater) {
            return response()->json(['message' => 'Pesanan ini bukan piutang.'], 409);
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
            return response()->json([
                'message' => collect($e->errors())->flatten()->first(),
            ], 422);
        }

        return response()->json(['message' => 'Pembayaran dikonfirmasi.']);
    }

    public function confirmCash(Order $order): JsonResponse|RedirectResponse
    {
        if ($order->status !== OrderStatus::Pending || $order->payment_method !== PaymentMethod::Cash) {
            return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
        }

        try {
            return response()->json($this->orderProcessingService->confirmCash($order));
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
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
        if ($order->status !== OrderStatus::Pending || $order->payment_method !== PaymentMethod::Qris) {
            return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
        }

        // Saat fitur bukti QRIS dimatikan, penerimaan bukti ditutup. Penerimaan
        // tanpa bukti tetap dibuka agar pembayaran QRIS tidak ikut mati.
        if ($order->qris_status === QrisStatus::ProofSubmitted && ! Feature::enabled('qris_proof')) {
            abort(404);
        }

        try {
            if ($order->qris_status === QrisStatus::ProofSubmitted) {
                $this->orderProcessingService->acceptQrisProof($order);
            } elseif ($order->qris_status === null && $order->payment_proof === null) {
                $this->orderProcessingService->acceptQrisWithoutProof($order);
            } else {
                return response()->json(['message' => 'Bukti QRIS tidak dalam status review.'], 409);
            }

            return response()->json(['message' => 'Pembayaran QRIS diterima. Pesanan diproses.']);
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function rejectQrisProof(Request $request, Order $order): JsonResponse
    {
        if ($order->qris_status !== QrisStatus::ProofSubmitted) {
            return response()->json(['message' => 'Bukti QRIS tidak dalam status review.'], 409);
        }

        $request->validate(['reason' => 'required|string|max:500']);

        try {
            $this->orderProcessingService->rejectQrisProof($order, $request->reason);

            return response()->json(['message' => 'Bukti QRIS ditolak.']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Sajikan bukti dari disk privat lewat URL bertanda tangan berumur pendek.
     */
    public function showQrisProof(Order $order)
    {
        if (! $order->payment_proof) {
            abort(404);
        }

        $disk = Storage::disk(UploadQrisProofAction::DISK);

        if (! $disk->exists($order->payment_proof)) {
            abort(404);
        }

        return response()->file($disk->path($order->payment_proof));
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
}
