<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\CafeTable;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\DraftOrderReaper;
use App\Services\Orders\OrderLineBuilder;
use App\Services\Stock\AggregateStockValidator;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Services\Stock\StockReservationService;
use App\Support\CustomerSession;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Use case: membuat draft pesanan QR pelanggan dan menahan stok selama TTL.
 *
 * Draft belum menjadi pesanan yang dikonfirmasi: status tetap Draft dan
 * payment_method null sampai pelanggan menekan Konfirmasi Pembayaran. Draft
 * sebelumnya milik sesi yang sama diganti agar tidak ada pesanan/reservasi
 * ganda.
 *
 * Transaction: yes (order, item, reservasi stok, dan sesi pelanggan).
 * Side effects: orders, order_items, stock_reservations, customer session.
 * Caller: CustomerOrderController.
 */
class PlaceCustomerOrderAction
{
    public function __construct(
        protected StockReservationService $stockReservations,
        protected OrderLineBuilder $lineBuilder,
        protected AggregateStockValidator $aggregateStock,
        protected ExpiredReservationReleaser $expiredReservations,
        protected DraftOrderReaper $draftReaper,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        // No scheduler on Vercel Hobby/Android: clear expired holds and stale
        // drafts before this order competes for availability. Idempotent.
        $this->expiredReservations->releaseOpportunistically();
        $this->draftReaper->reapOpportunistically();

        // Keranjang mobile mengirim `customer_phone`, pemanggil lain memakai
        // `phone`; terima keduanya agar nomor benar-benar tersimpan dan bisa
        // mengikat identitas sesi ke pesanan ini.
        $request->merge([
            'phone' => $request->input('phone', $request->input('customer_phone')),
        ]);

        // Satu sumber batas jumlah: config yang sama dibagikan ke frontend.
        $maxItemQuantity = (int) config('limits.customer_max_item_quantity');
        $maxItemQuantityLabel = number_format($maxItemQuantity, 0, ',', '.');

        $request->validate([
            'customer_name' => 'required|string|min:2|max:255',
            'phone' => ['nullable', 'string', 'regex:/^[0-9]{10,15}$/'],
            // Client tidak boleh menentukan id meja; meja diambil dari sesi
            // hasil scan short code.
            'table_id' => 'prohibited',
            'table_code' => 'nullable|string|size:8|exists:cafe_tables,short_code',
            'has_discount_access' => 'boolean',
            'items' => 'required|array|min:1',
            'items.*.menu_id' => [
                'required',
                'integer',
                Rule::exists('menus', 'id')->whereNull('deleted_at'),
            ],
            'items.*.quantity' => "required|integer|min:1|max:{$maxItemQuantity}",
        ], [
            'customer_name.required' => 'Nama wajib diisi.',
            'phone.regex' => 'Nomor telepon harus 10–15 digit angka, contoh 081234567890.',
            'items.required' => 'Pesanan tidak boleh kosong.',
            'items.min' => 'Minimal 1 item dalam pesanan.',
            // Pesan sengaja tidak memakai :max mentah dan tidak menyebut
            // path seperti `items.0.quantity` yang membingungkan pelanggan.
            'items.*.quantity.max' => "Jumlah per menu maksimal {$maxItemQuantityLabel}.",
            'items.*.quantity.min' => 'Jumlah per menu minimal 1.',
            'table_id.prohibited' => 'Meja ditentukan server dari QR yang discan.',
        ]);

        $table = CustomerSession::table();

        if (! $table && is_string($request->input('table_code'))) {
            $table = CafeTable::where('short_code', $request->input('table_code'))->first();
        }

        if (! $table) {
            throw ValidationException::withMessages([
                'table_code' => 'Meja tidak valid. Silakan scan ulang QR meja.',
            ]);
        }

        CustomerSession::bindTable($table);

        $removedDraftIds = [];

        $order = DB::transaction(function () use ($request, $table, &$removedDraftIds) {
            $removedDraftIds = [];
            $hasDiscountAccess = (bool) $request->input('has_discount_access', false);

            // Ganti draft sebelumnya milik sesi ini: lepas hold-nya lewat
            // service reservasi lalu hapus order draft di transaksi yang sama.
            // Non-draft tidak pernah disentuh dan rollback memulihkan draft
            // lama bila pesanan baru gagal disimpan.
            $rememberedIds = CustomerSession::rememberedOrderIds();

            if ($rememberedIds !== []) {
                $previousDrafts = Order::query()
                    ->whereIn('id', $rememberedIds)
                    ->where('status', OrderStatus::Draft->value)
                    ->get();

                foreach ($previousDrafts as $draft) {
                    $this->stockReservations->releaseForOrder($draft, 'replaced');
                    $draft->delete();
                    $removedDraftIds[] = (int) $draft->getKey();
                }
            }

            $order = Order::create([
                'customer_name' => $request->customer_name,
                'phone' => $request->phone,
                'table_id' => $table->id,
                'cashier_id' => null,
                'order_type' => 'qr',
                'status' => OrderStatus::Draft->value,
                'total_amount' => 0,
            ]);

            // Selalu baca menu baru di dalam transaksi dan kunci barisnya:
            // model dari cache masih bisa melaporkan menu nonaktif sebagai tersedia.
            $lines = $this->lineBuilder->build(
                $order,
                $request->items,
                fn (Menu $menu): int => $menu->priceFor($hasDiscountAccess),
            );

            // Validasi per-menu tidak cukup: dua menu yang berbagi bahan bisa
            // lolos satu per satu walau total kebutuhan pesanan melebihi stok.
            // Kunci baris bahan di dalam transaksi ini agar pesanan bersamaan
            // tidak dapat sama-sama lolos. Bila gagal, seluruh transaksi
            // (termasuk order yang baru dibuat) ikut dibatalkan.
            try {
                $this->aggregateStock->assertSufficient($lines['quantities']);
            } catch (InsufficientStockException) {
                throw ValidationException::withMessages(['items' => 'Stok habis']);
            }

            // Bulk insert melewati event `creating` milik HasPublicId, jadi
            // `public_id` harus dibuat per baris sebelum insert.
            OrderItem::insert(array_map(
                static fn (array $row): array => [
                    ...$row,
                    PublicId::COLUMN => PublicId::generate(),
                ],
                $lines['rows'],
            ));

            // QR order belum dibayar: tahan stok 30 menit tanpa memotong batch.
            // Bila stok tidak cukup, batalkan seluruh transaksi (order ikut batal)
            // dan laporkan sebagai 422 agar keranjang pelanggan bisa menyesuaikan.
            try {
                $this->stockReservations->reserveForOrder($order, $lines['quantities']);
            } catch (InsufficientStockException) {
                throw ValidationException::withMessages(['items' => 'Stok habis']);
            }

            $order->update(['total_amount' => $lines['total']]);

            return $order;
        }, 3);

        foreach ($removedDraftIds as $removedDraftId) {
            CustomerSession::forgetOrder($removedDraftId);
        }

        // Ikat identitas pelanggan anonim ke sesi browser ini agar
        // permintaan riwayat/pembayaran/status berikutnya dapat diotorisasi
        // terhadapnya, bukan terhadap identitas dari klien.
        CustomerSession::bind($order->customer_name, $order->phone);
        CustomerSession::rememberOrder($order);

        return response()->json([
            // `id` hanya untuk key/join internal. Semua URL wajib memakai
            // `public_id`; `order_id` dipertahankan sebagai alias route-safe
            // agar klien lama yang langsung mengarahkan ke halaman pembayaran
            // tidak lagi menghasilkan 404.
            'id' => $order->id,
            'public_id' => $order->public_id,
            'order_id' => $order->public_id,
            'order_code' => $order->order_code,
            'total_amount' => $order->total_amount,
        ], 201);
    }
}
