<?php

namespace Tests\Feature\Admin;

use App\Filament\Widgets\PemakaianBahanBakuWidget;
use App\Filament\Widgets\PenjualanChartWidget;
use App\Models\Ingredient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

class BusinessDayWidgetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_penjualan_chart_groups_orders_by_the_jakarta_business_day(): void
    {
        // 01:00 WIB on 1 January, 01:00 WIB on 2 January, and 01:00 WIB on 3 January.
        $this->insertOrder('ORD-JAN-1', 1000, '2025-12-31 18:00:00');
        $this->insertOrder('ORD-JAN-2', 2000, '2026-01-01 18:00:00');
        $this->insertOrder('ORD-JAN-3', 3000, '2026-01-02 18:00:00');

        $widget = new PenjualanChartWidget;
        $widget->from = '2026-01-01';
        $widget->until = '2026-01-02';

        $data = $this->invokeData($widget);

        $this->assertSame(['01 Jan', '02 Jan'], $data['labels']);
        $this->assertSame([1000.0, 2000.0], array_map('floatval', $data['datasets'][0]['data']));
    }

    public function test_pemakaian_bahan_baku_groups_movements_by_the_jakarta_business_day(): void
    {
        $ingredient = Ingredient::factory()->create([
            'name' => 'Bahan Uji',
            'unit' => 'kg',
            'batch_mode' => 'fefo',
        ]);

        // 01:00 WIB on 1 January, 01:00 WIB on 2 January, and 01:00 WIB on 3 January.
        $this->insertMovement($ingredient->id, -1, '2025-12-31 18:00:00');
        $this->insertMovement($ingredient->id, -2, '2026-01-01 18:00:00');
        $this->insertMovement($ingredient->id, -4, '2026-01-02 18:00:00');

        $widget = new PemakaianBahanBakuWidget;
        $widget->from = '2026-01-01';
        $widget->until = '2026-01-02';
        $widget->filter = 'Bahan Uji';

        $data = $this->invokeData($widget);

        $this->assertSame(['01 Jan', '02 Jan'], $data['labels']);
        $this->assertSame([1.0, 2.0], array_map('floatval', $data['datasets'][0]['data']));
    }

    private function insertOrder(string $code, int $total, string $createdAt): void
    {
        DB::table('orders')->insert([
            'order_code' => $code,
            'status' => 'completed',
            'order_type' => 'dine-in',
            'receipt_token' => (string) Str::uuid(),
            'total_amount' => $total,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertMovement(int $ingredientId, float $change, string $createdAt): void
    {
        DB::table('stock_movements')->insert([
            'ingredient_id' => $ingredientId,
            'movement_type' => 'sale',
            'quantity_before' => 10,
            'quantity_change' => $change,
            'quantity_after' => 10 + $change,
            'reference' => 'TEST',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function invokeData(object $widget): array
    {
        $method = new ReflectionMethod($widget, 'getData');
        $method->setAccessible(true);

        return $method->invoke($widget);
    }
}
