<?php

namespace Tests\Feature\Exports;

use App\Enums\MenuStatus;
use App\Exports\IngredientUsageExport;
use App\Exports\ProfitExport;
use App\Exports\SalesExport;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Batas hari dan tampilan waktu ekspor harus mengikuti kalender bisnis
 * Asia/Jakarta, bukan UTC. Penyimpanan tetap UTC; hanya range query,
 * pengelompokan harian, dan kolom tanggal yang dikonversi.
 */
class ExportBusinessTimeTest extends TestCase
{
    use RefreshDatabase;

    private const JANUARY_FIRST_NOON_UTC = '2026-01-01 05:00:00';

    private const JANUARY_FIRST_MIDNIGHT_UTC = '2025-12-31 18:00:00';

    private const JANUARY_SECOND_MIDNIGHT_UTC = '2026-01-01 18:00:00';

    public function test_sales_export_uses_the_jakarta_day_boundary_and_displays_jakarta_time(): void
    {
        $this->salesOrder('ORD-BOUNDARY-NOON', self::JANUARY_FIRST_NOON_UTC);
        $this->salesOrder('ORD-BOUNDARY-EARLY', self::JANUARY_FIRST_MIDNIGHT_UTC);
        $this->salesOrder('ORD-BOUNDARY-NEXT-DAY', self::JANUARY_SECOND_MIDNIGHT_UTC);

        $sheets = $this->exportSheets(new SalesExport, '2026-01-01', '2026-01-01');

        $this->assertSame(['Penjualan', 'Item Pesanan', 'Pembayaran Piutang'], array_keys($sheets));

        $orders = array_slice($sheets['Penjualan'], 1);

        $this->assertCount(2, $orders, 'Hanya dua pesanan yang jatuh pada 1 Januari WIB.');
        $this->assertSame(
            [
                ['ORD-BOUNDARY-NOON', '2026-01-01 12:00:00'],
                ['ORD-BOUNDARY-EARLY', '2026-01-01 01:00:00'],
            ],
            array_map(fn (array $row): array => [(string) $row[1], (string) $row[2]], $orders),
        );

        foreach ($orders as $row) {
            $this->assertSame('2026-01', (string) $row[0], 'Kolom bulan harus bulan bisnis, bukan bulan UTC.');
        }

        $this->assertNotContains(
            'ORD-BOUNDARY-NEXT-DAY',
            array_map(fn (array $row): string => (string) $row[1], $orders),
            'Pesanan 2 Januari 01:00 WIB tidak boleh masuk laporan 1 Januari.',
        );
    }

    public function test_profit_export_groups_orders_by_the_jakarta_business_day(): void
    {
        $menu = $this->menu();

        foreach ([
            'ORD-PROFIT-EARLY' => self::JANUARY_FIRST_MIDNIGHT_UTC,
            'ORD-PROFIT-NOON' => self::JANUARY_FIRST_NOON_UTC,
            'ORD-PROFIT-NEXT-DAY' => self::JANUARY_SECOND_MIDNIGHT_UTC,
        ] as $code => $createdAt) {
            $this->salesOrder($code, $createdAt, $menu);
        }

        $exporter = new ProfitExport;
        $sheets = $this->exportSheets($exporter, '2025-12-31', '2026-01-02');

        $rows = array_slice($sheets['2026-01'], 1);

        $this->assertSame(
            [
                ['2026-01-01', 2],
                ['2026-01-02', 1],
            ],
            array_map(fn (array $row): array => [(string) $row[0], (int) $row[1]], $rows),
            'Pesanan 31 Des 18:00 UTC dan 1 Jan 05:00 UTC sama-sama tanggal bisnis 1 Januari.',
        );

        $this->assertSame(2, $exporter->countRows('2025-12-31', '2026-01-02'));
    }

    public function test_ingredient_usage_export_uses_the_jakarta_day_boundary_and_date(): void
    {
        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Batas Waktu',
            'unit' => 'gram',
            'low_stock_threshold' => 10,
            'batch_mode' => 'fefo',
        ]);

        foreach ([
            'ORD-USAGE-NOON' => self::JANUARY_FIRST_NOON_UTC,
            'ORD-USAGE-EARLY' => self::JANUARY_FIRST_MIDNIGHT_UTC,
            'ORD-USAGE-NEXT-DAY' => self::JANUARY_SECOND_MIDNIGHT_UTC,
        ] as $reference => $createdAt) {
            DB::table('stock_movements')->insert([
                'ingredient_id' => $ingredient->getKey(),
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => $reference,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $firstDay = array_slice(
            $this->exportSheets(new IngredientUsageExport, '2026-01-01', '2026-01-01')['2026-01'],
            1,
        );

        $this->assertSame(
            ['ORD-USAGE-NOON', 'ORD-USAGE-EARLY'],
            array_map(fn (array $row): string => (string) $row[6], $firstDay),
        );

        foreach ($firstDay as $row) {
            $this->assertSame('2026-01-01', (string) $row[0]);
        }

        $secondDay = array_slice(
            $this->exportSheets(new IngredientUsageExport, '2026-01-02', '2026-01-02')['2026-01'],
            1,
        );

        $this->assertCount(1, $secondDay);
        $this->assertSame('2026-01-02', (string) $secondDay[0][0]);
        $this->assertSame('ORD-USAGE-NEXT-DAY', (string) $secondDay[0][6]);
    }

    private function salesOrder(string $code, string $createdAtUtc, ?Menu $menu = null): Order
    {
        $order = Order::create([
            'order_code' => $code,
            'cashier_id' => null,
            'status' => 'completed',
            'order_type' => 'cashier',
            'payment_method' => 'cash',
            'total_amount' => 10000,
        ]);

        $order->created_at = Carbon::parse($createdAtUtc, 'UTC');
        $order->saveQuietly();

        if ($menu instanceof Menu) {
            OrderItem::create([
                'order_id' => $order->getKey(),
                'menu_id' => $menu->getKey(),
                'quantity' => 1,
                'unit_price' => 10000,
                'cost_price' => 4000,
                'subtotal' => 10000,
            ]);
        }

        return $order;
    }

    private function menu(): Menu
    {
        return Menu::create([
            'category_id' => Category::factory()->create()->getKey(),
            'name' => 'Kopi Waktu',
            'price' => 10000,
            'cost_price' => 4000,
            'status' => MenuStatus::Active->value,
        ]);
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function exportSheets(SalesExport|ProfitExport|IngredientUsageExport $exporter, string $from, string $to): array
    {
        $path = tempnam(sys_get_temp_dir(), 'export_time_').'.xlsx';

        try {
            $exporter->export($path, $from, $to);

            $reader = new Reader;
            $reader->open($path);

            $sheets = [];

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $rows = [];

                    foreach ($sheet->getRowIterator() as $row) {
                        $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                    }

                    $sheets[$sheet->getName()] = $rows;
                }
            } finally {
                $reader->close();
            }

            return $sheets;
        } finally {
            @unlink($path);
        }
    }
}
