<?php

namespace Tests\Feature\Datamining\Fixtures;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dataset minimal (satu menu, satu pesanan selesai) agar runner dapat membaca
 * dataset bounded sebelum memanggil service Python.
 */
trait SeedsDataminingOrders
{
    protected function seedDataminingOrders(): void
    {
        $now = '2026-01-01 10:00:00';

        $categoryId = DB::table('menu_categories')->insertGetId([
            'name' => 'Minuman',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menus')->insert([
            'id' => 1,
            'category_id' => $categoryId,
            'name' => 'Kopi',
            'price' => 20000,
            'cost_price' => 8000,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('orders')->insert([
            'id' => 1,
            'order_code' => 'ORD-001',
            'status' => 'completed',
            'order_type' => 'dine-in',
            'receipt_token' => (string) Str::uuid(),
            'total_amount' => 40000,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ]);

        DB::table('order_items')->insert([
            'order_id' => 1,
            'menu_id' => 1,
            'quantity' => 2,
            'unit_price' => 20000,
            'cost_price' => 8000,
            'subtotal' => 40000,
        ]);
    }
}
