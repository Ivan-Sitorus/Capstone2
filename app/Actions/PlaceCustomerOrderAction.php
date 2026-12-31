<?php

namespace App\Actions;

use App\Services\Orders\CustomerOrderPlacement;
use App\Support\CustomerSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * HTTP adapter untuk use case pembuatan draft pesanan QR pelanggan.
 *
 * Validasi input HTTP tetap di sini karena aturannya bergantung pada config
 * dan bentuk request; logika domain (transaksi, reservasi stok, sesi, draft
 * replacement) ada di CustomerOrderPlacement agar seeder/CLI dapat memanggil
 * use case yang sama tanpa memalsukan Request.
 *
 * Caller: CustomerOrderController.
 */
class PlaceCustomerOrderAction
{
    public function __construct(
        protected CustomerOrderPlacement $placement,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        // Keranjang mobile mengirim `customer_phone`, pemanggil lain memakai
        // `phone`; terima keduanya agar nomor benar-benar tersimpan dan bisa
        // mengikat identitas sesi ke pesanan ini.
        $merge = [
            'phone' => $request->input('phone', $request->input('customer_phone')),
        ];

        // Identitas yang sudah terikat di sesi server adalah kanonik: nilai
        // kiriman klien tidak boleh menimpa nama, telepon, atau akses diskon.
        if (CustomerSession::hasIdentity()) {
            $merge['customer_name'] = CustomerSession::name();
            $merge['phone'] = CustomerSession::phone();

            $discountAccess = CustomerSession::discountAccess();

            if ($discountAccess !== null) {
                $merge['has_discount_access'] = $discountAccess;
            }
        }

        $request->merge($merge);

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

        $order = $this->placement->place([
            'customer_name' => $request->customer_name,
            'phone' => $request->phone,
            'table_code' => $request->input('table_code'),
            'has_discount_access' => $request->input('has_discount_access', false),
            'items' => $request->items,
        ]);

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
