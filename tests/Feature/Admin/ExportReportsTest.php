<?php

namespace Tests\Feature\Admin;

use App\Enums\MenuStatus;
use App\Enums\MovementType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exports\IngredientStockExport;
use App\Exports\IngredientUsageExport;
use App\Exports\ProfitExport;
use App\Exports\ReportExport;
use App\Exports\SalesExport;
use App\Filament\Pages\ExportReports;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class ExportReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_export_reports_page(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->get('/admin/ekspor-laporan')
            ->assertOk()
            ->assertSee('Penjualan')
            ->assertSee('Pendapatan &amp; Laba', escape: false)
            ->assertSee('Data Bahan Baku')
            ->assertSee('Pemakaian Bahan Baku');
    }

    public function test_guest_is_redirected_from_export_reports_page(): void
    {
        $this->get('/admin/ekspor-laporan')
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_end_date_must_not_be_before_start_date(): void
    {
        Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-10-10')
            ->set('ranges.sales.end', '2026-10-01')
            ->call('download', 'sales')
            ->assertHasErrors(['ranges.sales.end']);
    }

    public function test_date_range_must_not_exceed_366_days(): void
    {
        Livewire::test(ExportReports::class)
            ->set('ranges.profit.start', '2025-01-01')
            ->set('ranges.profit.end', '2026-10-01')
            ->call('download', 'profit')
            ->assertHasErrors(['ranges.profit.end']);
    }

    public function test_date_range_limit_is_read_from_config(): void
    {
        config(['limits.report_max_days' => 30]);

        Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-01-01')
            ->set('ranges.sales.end', '2026-02-15')
            ->call('download', 'sales')
            ->assertHasErrors(['ranges.sales.end']);
    }

    public function test_export_is_deferred_outside_normal_mode(): void
    {
        config(['limits.mode' => 'CONSERVE']);

        Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-10-01')
            ->set('ranges.sales.end', '2026-10-31')
            ->call('download', 'sales')
            ->assertHasNoErrors()
            ->assertNotified('Ekspor ditunda');
    }

    public function test_each_report_has_the_expected_header_row(): void
    {
        $expected = [
            SalesExport::class => [
                'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Kasir', 'Tipe Pesanan',
                'Metode Pembayaran', 'Status', 'Subtotal', 'Diskon', 'Total',
            ],
            ProfitExport::class => ['Tanggal', 'Jumlah Pesanan', 'Pendapatan', 'HPP', 'Laba Kotor'],
            IngredientStockExport::class => [
                'Bahan Baku', 'Satuan', 'Stok Saat Ini', 'Ambang Stok Rendah',
                'Jumlah Batch', 'Kedaluwarsa Terdekat', 'Pemasok',
            ],
            IngredientUsageExport::class => [
                'Tanggal & Waktu', 'Bahan Baku', 'Menu', 'Jumlah Digunakan', 'Satuan',
                'Tipe Pergerakan', 'Referensi',
            ],
        ];

        foreach ($expected as $export => $headers) {
            $path = $this->exportToTemp(new $export);

            try {
                $rows = $this->readRows($path);
                $this->assertSame($headers, $rows[0], $export.' header row mismatch.');
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_sales_export_contains_fixture_row_and_no_styling(): void
    {
        $this->createOrderFixture();

        $path = $this->exportToTemp(new SalesExport);

        try {
            [$rows, $headerStyles] = $this->readSheet($path);

            $this->assertSame([
                'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Kasir', 'Tipe Pesanan',
                'Metode Pembayaran', 'Status', 'Subtotal', 'Diskon', 'Total',
            ], $rows[0]);

            $this->assertSame([
                'ORD-TEST-0001',
                '2026-10-15 10:30:00',
                'Budi Pelanggan',
                'Kasir Test',
                'Input Kasir',
                'Tunai',
                'Selesai',
                20000,
                2000,
                18000,
            ], $rows[1]);

            foreach ($headerStyles as $style) {
                $this->assertFalse($style->isFontBold(), 'Header must not be bold.');
                $this->assertFalse($style->hasSetFontBold(), 'Header must not set a bold style.');
                $this->assertFalse($style->hasSetFontColor(), 'Header must not set a font color.');
                $this->assertNull($style->getBackgroundColor(), 'Header must not have a fill color.');
                $this->assertNull($style->getBorder(), 'Header must not have borders.');
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_profit_export_uses_snapshotted_cost_price_and_discount(): void
    {
        $this->createOrderFixture();

        $path = $this->exportToTemp(new ProfitExport);

        try {
            $rows = $this->readRows($path);

            $this->assertSame(['2026-10-15', 1, 20000, 8000, 10000], $rows[1]);
        } finally {
            @unlink($path);
        }
    }

    public function test_stock_and_usage_exports_include_fixture_rows(): void
    {
        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Uji',
            'unit' => 'gram',
            'low_stock_threshold' => 50,
            'batch_mode' => 'fefo',
        ]);

        IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 100,
            'expiry_date' => '2026-12-31',
            'supplier_name' => 'PT Uji',
            'received_at' => Carbon::parse('2026-10-10 08:00:00'),
            'payment_status' => 'paid',
        ]);

        $movement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'movement_type' => 'sale',
            'source_type' => 'order_item',
            'quantity_before' => 100,
            'quantity_change' => -2,
            'quantity_after' => 98,
            'reference' => 'ORD-TEST-0001',
        ]);
        $movement->created_at = Carbon::parse('2026-10-15 10:30:00');
        $movement->saveQuietly();

        $stockPath = $this->exportToTemp(new IngredientStockExport);
        $usagePath = $this->exportToTemp(new IngredientUsageExport);

        try {
            $stockRows = $this->readRows($stockPath);
            $this->assertEquals(
                ['Kopi Uji', 'Gram (g)', 100.0, 50.0, 1, '2026-12-31', 'PT Uji'],
                $stockRows[1],
            );

            $usageRows = $this->readRows($usagePath);
            $this->assertEquals(
                ['2026-10-15', 'Kopi Uji', '', 2.0, 'Gram (g)', 'Penjualan', 'ORD-TEST-0001'],
                $usageRows[1],
            );
        } finally {
            @unlink($stockPath);
            @unlink($usagePath);
        }
    }

    public function test_row_counts_match_source_rows(): void
    {
        $this->createOrderFixture();

        $oldOrder = Order::create([
            'order_code' => 'ORD-TEST-OLD',
            'cashier_id' => null,
            'status' => 'completed',
            'order_type' => 'cashier',
            'payment_method' => 'cash',
            'total_amount' => 5000,
        ]);
        $oldOrder->created_at = Carbon::parse('2026-09-30 09:00:00');
        $oldOrder->saveQuietly();

        $this->assertSame(1, $this->exportedRowCount(new SalesExport));

        $this->assertSame(1, $this->exportedRowCount(new ProfitExport));

        $ingredient = Ingredient::factory()->create(['name' => 'Kopi Uji', 'unit' => 'gram', 'batch_mode' => 'fefo']);
        Ingredient::factory()->create(['name' => 'Gula Uji', 'unit' => 'gram', 'batch_mode' => 'fefo']);
        $deleted = Ingredient::factory()->create(['name' => 'Bahan Dihapus', 'unit' => 'gram', 'batch_mode' => 'fefo']);
        $deleted->delete();

        foreach ([
            ['2026-10-02 08:00:00', -1],
            ['2026-10-03 08:00:00', -2],
            ['2026-09-30 08:00:00', -3],
            ['2026-10-04 08:00:00', 5],
        ] as [$at, $change]) {
            $movement = StockMovement::create([
                'ingredient_id' => $ingredient->id,
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => $change,
                'quantity_after' => 10 + $change,
                'reference' => 'ORD-UJI',
            ]);
            $movement->created_at = Carbon::parse($at);
            $movement->saveQuietly();
        }

        $this->assertSame(2, $this->exportedRowCount(new IngredientStockExport), 'Satu baris per bahan baku aktif.');
        $this->assertSame(2, $this->exportedRowCount(new IngredientUsageExport), 'Hanya pemakaian (perubahan negatif) dalam rentang.');
    }

    public function test_usage_export_translates_every_movement_type(): void
    {
        $ingredient = Ingredient::factory()->create(['name' => 'Gula Uji', 'unit' => 'kg', 'batch_mode' => 'fefo']);

        $expected = [
            MovementType::Sale->value => 'Penjualan',
            MovementType::Purchase->value => 'Pembelian',
            MovementType::AdjustmentIncrease->value => 'Penambahan Manual',
            MovementType::AdjustmentDecrease->value => 'Pengurangan Manual',
            MovementType::Waste->value => 'Kedaluwarsa/Rusak',
            MovementType::Correction->value => 'Koreksi',
        ];

        $day = 1;

        foreach (array_keys($expected) as $type) {
            $movement = StockMovement::create([
                'ingredient_id' => $ingredient->id,
                'movement_type' => $type,
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => 'REF-'.$type,
            ]);
            $movement->created_at = Carbon::parse(sprintf('2026-10-%02d 08:00:00', $day++));
            $movement->saveQuietly();
        }

        $path = $this->exportToTemp(new IngredientUsageExport);

        try {
            $rows = $this->readRows($path);

            $labels = array_map(fn (array $row): string => (string) $row[5], array_slice($rows, 1));

            $this->assertSame(array_values($expected), $labels);
            $this->assertSame('Kilogram (kg)', $rows[1][4]);
        } finally {
            @unlink($path);
        }
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function createOrderFixture(): void
    {
        $cashier = User::factory()->create([
            'name' => 'Kasir Test',
            'role' => UserRole::Cashier,
            'status' => UserStatus::Active,
        ]);

        $category = Category::factory()->create();

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Kopi Test',
            'price' => 10000,
            'cost_price' => 4000,
            'status' => MenuStatus::Active->value,
        ]);

        $order = Order::create([
            'order_code' => 'ORD-TEST-0001',
            'customer_name' => 'Budi Pelanggan',
            'cashier_id' => $cashier->id,
            'status' => 'completed',
            'order_type' => 'cashier',
            'payment_method' => 'cash',
            'total_amount' => 18000,
        ]);

        $order->created_at = Carbon::parse('2026-10-15 10:30:00');
        $order->saveQuietly();

        OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'unit_price' => 10000,
            'cost_price' => 4000,
            'subtotal' => 20000,
        ]);
    }

    private function exportToTemp(ReportExport $export): string
    {
        $path = tempnam(sys_get_temp_dir(), 'minepos_export_');

        $export->export($path, '2026-10-01', '2026-10-31');

        return $path;
    }

    private function exportedRowCount(ReportExport $export): int
    {
        $path = $this->exportToTemp($export);

        try {
            return $export->rowCount();
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function readRows(string $path): array
    {
        [$rows] = $this->readSheet($path);

        return $rows;
    }

    /**
     * @return array{0: list<list<mixed>>, 1: list<Style>}
     */
    private function readSheet(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);

        $rows = [];
        $headerStyles = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    /** @var list<Cell> $cells */
                    $cells = $row->getCells();

                    if ($rows === []) {
                        $headerStyles = array_map(
                            fn (Cell $cell) => $cell->getStyle(),
                            $cells,
                        );
                    }

                    $rows[] = array_map(
                        fn (Cell $cell) => $cell->getValue(),
                        $cells,
                    );
                }

                break;
            }
        } finally {
            $reader->close();
        }

        return [$rows, $headerStyles];
    }
}
