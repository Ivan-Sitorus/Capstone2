<?php

namespace App\Http\Requests;

use App\Services\Stock\AggregateStockValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function __construct(
        protected AggregateStockValidator $aggregateStock,
        array $query = [],
        array $request = [],
        array $attributes = [],
        array $cookies = [],
        array $files = [],
        array $server = [],
        $content = null
    ) {
        parent::__construct($query, $request, $attributes, $cookies, $files, $server, $content);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => 'required|array|min:1',
            'items.*.menu_id' => [
                'required',
                'integer',
                // Soft-deleted menus must not be orderable even though the row
                // is kept for history/audit.
                Rule::exists('menus', 'id')->whereNull('deleted_at'),
            ],
            'items.*.quantity' => 'required|integer|min:1|max:999999',
            'payment_method' => 'required|in:cash,qris,pay_later',
            'customer_name' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:20',
            'has_discount_access' => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Keranjang tidak boleh kosong.',
            'items.min' => 'Minimal 1 item dalam pesanan.',
            'items.*.menu_id.exists' => 'Menu tidak ditemukan.',
            'items.*.quantity.min' => 'Jumlah item minimal 1.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $items = $this->input('items');

            if (! is_array($items) || $items === []) {
                return;
            }

            $quantities = $this->quantitiesToOrder($items);

            if ($quantities === []) {
                return;
            }

            // Pemeriksaan awal tanpa lock: keluhan stok dari grid POS yang
            // basi menjadi 422 sebelum pesanan dibuat. Pemeriksaan otoritatif
            // dan race-safe dijalankan ulang di dalam transaksi order dengan
            // kunci baris bahan.
            $shortages = $this->aggregateStock->shortages($quantities);

            if ($shortages !== []) {
                $validator->errors()->add('items', 'Stok habis');
            }
        });
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, int>
     */
    private function quantitiesToOrder(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['menu_id'], $item['quantity'])) {
                continue;
            }

            $menuId = (int) $item['menu_id'];
            $quantity = (int) $item['quantity'];

            if ($menuId <= 0 || $quantity <= 0) {
                continue;
            }

            $quantities[$menuId] = ($quantities[$menuId] ?? 0) + $quantity;
        }

        return $quantities;
    }
}
