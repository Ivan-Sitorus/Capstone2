<?php

namespace Tests\Feature\Datamining;

use App\Exceptions\QueryTooLargeException;
use App\Services\Datamining\DatasetQuery;
use App\Support\DataminingSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatasetQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedOrders();
    }

    public function test_prediction_dataset_uses_canonical_columns_and_date_bounds(): void
    {
        $dataset = (new DatasetQuery)->datasetFor(
            'prediction',
            '2026-01-01',
            '2026-01-31',
            DataminingSelection::fromInput([1], null, 2),
        );

        $this->assertSame(DatasetQuery::SCHEMA_VERSION, $dataset['schema_version']);
        $this->assertSame(2, $dataset['total_transactions']);
        $this->assertCount(2, $dataset['rows']);
        $this->assertSame(
            ['Tanggal', 'Nama Item', 'Jumlah', 'Keuntungan'],
            array_keys($dataset['rows'][0]),
        );
        $this->assertSame('Kopi', $dataset['rows'][0]['Nama Item']);
    }

    public function test_association_dataset_uses_transaction_rows(): void
    {
        $dataset = (new DatasetQuery)->datasetFor('association', '2026-01-01', '2026-01-01');

        $this->assertSame(1, $dataset['total_transactions']);
        $this->assertCount(2, $dataset['rows']);
        $this->assertSame(['Tanggal', 'Order_id', 'Nama Item'], array_keys($dataset['rows'][0]));
        $this->assertSame('ORD-001', $dataset['rows'][0]['Order_id']);
    }

    public function test_ingredient_dataset_is_derived_from_usage(): void
    {
        $dataset = (new DatasetQuery)->datasetFor(
            'clustering-bahan-baku',
            '2026-01-01',
            '2026-01-31',
        );

        $this->assertNotEmpty($dataset['rows']);
        $this->assertSame(
            ['Tanggal', 'Bahan_Baku', 'Unit', 'Jumlah_Digunakan'],
            array_keys($dataset['rows'][0]),
        );
        $this->assertSame('Susu', $dataset['rows'][0]['Bahan_Baku']);
        $this->assertSame('ml', $dataset['rows'][0]['Unit']);
    }

    public function test_date_bounds_and_grouping_use_the_jakarta_business_day(): void
    {
        // 1 January WIB spans 2025-12-31 17:00 UTC until 2026-01-01 17:00 UTC.
        $this->insertOrderWithItem('ORD-BEFORE', '2025-12-31 16:59:59');
        $this->insertOrderWithItem('ORD-START', '2025-12-31 17:00:00');
        $this->insertOrderWithItem('ORD-END', '2026-01-01 16:59:59');
        $this->insertOrderWithItem('ORD-AFTER', '2026-01-01 17:00:00');

        $dataset = (new DatasetQuery)->datasetFor('association', '2026-01-01', '2026-01-01');

        $this->assertSame(3, $dataset['total_transactions']);
        $this->assertSame(
            ['ORD-001', 'ORD-START', 'ORD-END'],
            array_values(array_unique(array_column($dataset['rows'], 'Order_id'))),
        );
        $this->assertSame(
            ['2026-01-01'],
            array_values(array_unique(array_column($dataset['rows'], 'Tanggal'))),
        );
    }

    public function test_unknown_type_is_rejected_before_query(): void
    {
        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('tidak dikenal');

        (new DatasetQuery)->datasetFor('drop-table');
    }

    public function test_empty_range_is_rejected_with_clear_message(): void
    {
        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Tidak ada data pesanan selesai');

        (new DatasetQuery)->datasetFor('prediction', '2026-02-01', '2026-02-02');
    }

    private function insertOrderWithItem(string $code, string $createdAt): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_code' => $code,
            'status' => 'completed',
            'order_type' => 'dine-in',
            'receipt_token' => (string) Str::uuid(),
            'total_amount' => 20000,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'menu_id' => 1,
            'quantity' => 1,
            'unit_price' => 20000,
            'cost_price' => 8000,
            'subtotal' => 20000,
        ]);
    }

    private function seedOrders(): void
    {
        $now = '2026-01-01 10:00:00';
        $categoryId = DB::table('menu_categories')->insertGetId([
            'name' => 'Minuman',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menus')->insert([
            [
                'id' => 1,
                'category_id' => $categoryId,
                'name' => 'Kopi',
                'price' => 20000,
                'cost_price' => 8000,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'category_id' => $categoryId,
                'name' => 'Roti',
                'price' => 15000,
                'cost_price' => 5000,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('orders')->insert([
            [
                'id' => 1,
                'order_code' => 'ORD-001',
                'status' => 'completed',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 55000,
                'created_at' => '2026-01-01 10:00:00',
                'updated_at' => '2026-01-01 10:00:00',
            ],
            [
                'id' => 2,
                'order_code' => 'ORD-002',
                'status' => 'completed',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 20000,
                'created_at' => '2026-01-02 10:00:00',
                'updated_at' => '2026-01-02 10:00:00',
            ],
            [
                'id' => 3,
                'order_code' => 'ORD-003',
                'status' => 'pending',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 99999,
                'created_at' => '2026-01-02 11:00:00',
                'updated_at' => '2026-01-02 11:00:00',
            ],
        ]);

        DB::table('order_items')->insert([
            [
                'order_id' => 1,
                'menu_id' => 1,
                'quantity' => 2,
                'unit_price' => 20000,
                'cost_price' => 8000,
                'subtotal' => 40000,
            ],
            [
                'order_id' => 1,
                'menu_id' => 2,
                'quantity' => 1,
                'unit_price' => 15000,
                'cost_price' => 5000,
                'subtotal' => 15000,
            ],
            [
                'order_id' => 2,
                'menu_id' => 1,
                'quantity' => 1,
                'unit_price' => 20000,
                'cost_price' => 8000,
                'subtotal' => 20000,
            ],
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Susu',
            'unit' => 'ml',
            'batch_mode' => 'none',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menu_ingredients')->insert([
            'menu_id' => 1,
            'ingredient_id' => $ingredientId,
            'quantity_used' => 10,
            'unit' => 'ml',
        ]);
    }
}
