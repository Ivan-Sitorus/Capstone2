<?php

namespace App\Actions;

use App\Enums\MenuStatus;
use App\Enums\OrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MenuUnavailableException;
use App\Models\CafeTable;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Stock\StockReservationService;
use App\Support\CustomerSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlaceCustomerOrderAction
{
    public function __construct(
        protected StockReservationService $stockReservations,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        // Keranjang mobile mengirim `customer_phone`, pemanggil lain memakai
        // `phone`; terima keduanya agar nomor benar-benar tersimpan dan bisa
        // mengikat identitas sesi ke pesanan ini.
        $request->merge([
            'phone' => $request->input('phone', $request->input('customer_phone')),
        ]);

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
            'items.*.quantity' => 'required|integer|min:1|max:20',
        ], [
            'customer_name.required' => 'Nama wajib diisi.',
            'phone.regex' => 'Nomor telepon tidak valid.',
            'items.required' => 'Pesanan tidak boleh kosong.',
            'items.min' => 'Minimal 1 item dalam pesanan.',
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

        return DB::transaction(function () use ($request, $table) {
            $hasDiscountAccess = (bool) $request->input('has_discount_access', false);

            $order = Order::create([
                'customer_name' => $request->customer_name,
                'phone' => $request->phone,
                'table_id' => $table->id,
                'cashier_id' => null,
                'order_type' => 'qr',
                'status' => OrderStatus::Pending->value,
                'total_amount' => 0,
            ]);

            $total = 0;
            $orderItemsToInsert = [];

            $menuIds = collect($request->items)->pluck('menu_id')->unique()->all();
            // Selalu baca menu baru di dalam transaksi dan kunci barisnya:
            // model dari cache masih bisa melaporkan menu nonaktif sebagai tersedia.
            $menus = Menu::whereIn('id', $menuIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $quantities = [];

            foreach ($request->items as $position => $item) {
                $menu = $menus->get($item['menu_id']);

                if (! $menu || $menu->status !== MenuStatus::Active) {
                    throw new MenuUnavailableException(
                        'Menu '.($menu?->name ?? "#{$item['menu_id']}").' tidak tersedia.'
                    );
                }

                $menuId = (int) $menu->id;
                $quantities[$menuId] = ($quantities[$menuId] ?? 0) + (int) $item['quantity'];

                $unitPrice = $menu->priceFor($hasDiscountAccess);
                $subtotal = $unitPrice * (int) $item['quantity'];

                $orderItemsToInsert[] = [
                    'order_id' => $order->id,
                    'menu_id' => $menu->id,
                    'item_position' => $position,
                    'quantity' => $item['quantity'],
                    'unit_price' => $unitPrice,
                    'cost_price' => (int) $menu->cost_price,
                    'subtotal' => $subtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $total += $subtotal;
            }

            OrderItem::insert($orderItemsToInsert);

            // QR order belum dibayar: tahan stok 30 menit tanpa memotong batch.
            // Bila stok tidak cukup, batalkan seluruh transaksi (order ikut batal)
            // dan laporkan sebagai 422 agar keranjang pelanggan bisa menyesuaikan.
            try {
                $this->stockReservations->reserveForOrder($order, $quantities);
            } catch (InsufficientStockException) {
                throw ValidationException::withMessages(['items' => 'Stok habis']);
            }

            $order->update(['total_amount' => $total]);

            // Ikat identitas pelanggan anonim ke sesi browser ini agar
            // permintaan riwayat/pembayaran/status berikutnya dapat diotorisasi
            // terhadapnya, bukan terhadap identitas dari klien.
            CustomerSession::bind($order->customer_name, $order->phone);
            CustomerSession::rememberOrder($order);

            return response()->json([
                'order_code' => $order->order_code,
                'total_amount' => $order->total_amount,
                'order_id' => $order->id,
            ], 201);
        }, 3);
    }
}
