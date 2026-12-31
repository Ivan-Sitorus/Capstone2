<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MenuUnavailableException;
use App\Models\CafeTable;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Stock\AggregateStockValidator;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Services\Stock\StockReservationService;
use App\Support\CustomerSession;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Use case: membuat draft pesanan QR pelanggan dan menahan stok selama TTL.
 *
 * Draft belum menjadi pesanan yang dikonfirmasi: status tetap Draft dan
 * payment_method null sejak "Lanjut Pembayaran" melewati pilihan pembayaran
 * hingga keputusan unggah/lewati bukti QRIS. Tunai atau QRIS dengan bukti
 * nonaktif (`qris_proof` off) dikonfirmasi saat "Konfirmasi Pembayaran";
 * QRIS dengan bukti aktif tetap Draft di halaman QRIS sampai bukti diunggah
 * atau dilewati, dan kembali dari halaman QRIS meninggalkan pesanan sebagai
 * Draft. Draft sebelumnya milik sesi yang sama diganti agar tidak ada
 * pesanan/reservasi ganda.
 *
 * Transaction: yes (order, item, reservasi stok, dan sesi pelanggan).
 * Side effects: orders, order_items, stock_reservations, customer session.
 * Caller: PlaceCustomerOrderAction, seeders/CLI.
 */
final class CustomerOrderPlacement
{
    public function __construct(
        protected StockReservationService $stockReservations,
        protected OrderLineBuilder $lineBuilder,
        protected AggregateStockValidator $aggregateStock,
        protected ExpiredReservationReleaser $expiredReservations,
        protected DraftOrderReaper $draftReaper,
        protected SubmittedOrderReaper $submittedReaper,
    ) {}

    /**
     * @param  array{
     *     customer_name: string,
     *     phone?: string|null,
     *     table_code?: string|null,
     *     has_discount_access?: bool,
     *     items: array<int, array{menu_id: int|string, quantity: int|string}>
     * }  $data
     * @param  bool  $bindSession  Bind the anonymous customer identity/table to
     *                             the current Laravel web session. HTTP callers
     *                             keep the default (true). CLI seeders pass false
     *                             because there is no request session, while all
     *                             order/stock use-case behaviour stays identical.
     *
     * @throws ValidationException
     * @throws MenuUnavailableException
     */
    public function place(array $data, bool $bindSession = true): Order
    {
        // No scheduler on Vercel Hobby/Android: clear expired holds and stale
        // drafts before this order competes for availability. Idempotent.
        $this->expiredReservations->releaseOpportunistically();
        $this->draftReaper->reapOpportunistically();
        $this->submittedReaper->reapOpportunistically();

        $table = $bindSession ? CustomerSession::table() : null;
        $tableCode = $data['table_code'] ?? null;

        if (! $table && is_string($tableCode)) {
            $table = CafeTable::where('short_code', $tableCode)->first();
        }

        if (! $table) {
            throw ValidationException::withMessages([
                'table_code' => 'Meja tidak valid. Silakan scan ulang QR meja.',
            ]);
        }

        if ($bindSession) {
            CustomerSession::bindTable($table);
        }

        $removedDraftIds = [];
        $hasDiscountAccess = (bool) ($data['has_discount_access'] ?? false);

        $order = DB::transaction(function () use ($data, $table, $bindSession, $hasDiscountAccess, &$removedDraftIds) {
            $removedDraftIds = [];

            // Ganti draft sebelumnya milik sesi ini: lepas hold-nya lewat
            // service reservasi lalu hapus order draft di transaksi yang sama.
            // Non-draft tidak pernah disentuh dan rollback memulihkan draft
            // lama bila pesanan baru gagal disimpan.
            $rememberedIds = $bindSession ? CustomerSession::rememberedOrderIds() : [];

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
                'customer_name' => $data['customer_name'],
                'phone' => $data['phone'] ?? null,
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
                $data['items'],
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

        if ($bindSession) {
            foreach ($removedDraftIds as $removedDraftId) {
                CustomerSession::forgetOrder($removedDraftId);
            }

            // Ikat identitas pelanggan anonim ke sesi browser ini agar
            // permintaan riwayat/pembayaran/status berikutnya dapat diotorisasi
            // terhadapnya, bukan terhadap identitas dari klien.
            CustomerSession::bind($order->customer_name, $order->phone);
            CustomerSession::bindDiscountAccess($hasDiscountAccess);
            CustomerSession::rememberOrder($order);
        }

        return $order;
    }
}
