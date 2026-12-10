<?php

namespace Tests\Feature\Admin;

use App\Enums\MenuStatus;
use App\Enums\MovementType;
use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exports\IngredientStockExport;
use App\Exports\IngredientUsageExport;
use App\Exports\ProfitExport;
use App\Exports\ReportExport;
use App\Exports\ReportType;
use App\Exports\SalesExport;
use App\Filament\Pages\ExportReports;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\ReportExport as ReportExportRecord;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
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

    public function test_default_range_uses_the_jakarta_month_and_day(): void
    {
        // 18:00 UTC on 31 December is already 01:00 WIB on 1 January.
        Carbon::setTestNow(Carbon::parse('2026-12-31 18:00:00', 'UTC'));

        try {
            $this->actingAs($this->admin(), 'admin');

            $page = Livewire::test(ExportReports::class);

            foreach (ReportType::cases() as $type) {
                $this->assertSame(
                    ['start' => '2027-01-01', 'end' => '2027-01-01'],
                    $page->get('ranges.'.$type->value),
                    $type->value.' must default to the Jakarta business month and day.',
                );
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_date_pickers_are_live_date_only_and_bounded(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $page = Livewire::test(ExportReports::class);
        $schema = $page->instance()->getSchema('form');

        $this->assertNotNull($schema);

        $pickers = collect($schema->getFlatComponents(withActions: false))
            ->filter(fn ($component): bool => $component instanceof DatePicker);

        $this->assertCount(8, $pickers);

        foreach ($pickers as $picker) {
            $this->assertTrue($picker->isLive(), $picker->getName().' should be live.');
            $this->assertFalse($picker->hasTime(), $picker->getName().' should not accept time.');
            $this->assertSame('d M Y', $picker->getDisplayFormat());
            $this->assertNotNull($picker->getMaxDate(), $picker->getName().' should have a maximum date.');
        }

        $end = $pickers->first(fn (DatePicker $picker): bool => $picker->getName() === 'sales.end');

        $this->assertNotNull($end);
        $this->assertNotNull($end->getMinDate(), 'Tanggal akhir harus dibatasi oleh tanggal mulai.');
    }

    public function test_export_page_uses_schema_and_has_no_custom_page_blade(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/filament/pages/export-reports.blade.php'));

        $source = file_get_contents(app_path('Filament/Pages/ExportReports.php'));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('filament.pages.export-reports', $source);
        $this->assertStringNotContainsString('protected string $view', $source);

        $method = new \ReflectionMethod(ExportReports::class, 'content');

        $this->assertSame(ExportReports::class, $method->getDeclaringClass()->getName());

        $this->actingAs($this->admin(), 'admin');

        $page = Livewire::test(ExportReports::class);

        $this->assertSame('filament-panels::pages.page', $page->instance()->getView());
    }

    public function test_section_action_creates_a_pending_audit_row_and_redirects_to_the_streamed_download(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();

        $this->actingAs($admin, 'admin');

        Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-10-01')
            ->set('ranges.sales.end', '2026-10-31')
            ->callAction(TestAction::make('export_sales')->schemaComponent('penjualan::ranges::section', 'form'))
            ->assertHasNoErrors()
            ->assertNotified('Unduhan dimulai')
            ->assertRedirectContains('/admin/exports/');

        $export = ReportExportRecord::query()->sole();

        $this->assertSame($admin->getKey(), $export->user_id);
        $this->assertSame('sales', $export->report_type);
        $this->assertSame('2026-10-01', $export->date_from->toDateString());
        $this->assertSame('2026-10-31', $export->date_to->toDateString());
        $this->assertSame(ReportExportStatus::Pending, $export->status);
        $this->assertSame(ReportExportRecord::DISK_STREAMED, $export->disk);
        $this->assertNull($export->path);
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_inline_range_error_clears_after_the_range_is_corrected(): void
    {
        $page = Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-10-10')
            ->set('ranges.sales.end', '2026-10-01')
            ->call('download', 'sales')
            ->assertHasErrors(['ranges.sales.end'])
            ->assertNotNotified();

        $page
            ->set('ranges.sales.end', '2026-10-15')
            ->assertHasNoErrors(['ranges.sales.end']);
    }

    public function test_inline_range_limit_error_clears_after_the_range_is_shortened(): void
    {
        config(['limits.report_max_days' => 30]);

        $page = Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-01-01')
            ->set('ranges.sales.end', '2026-02-15')
            ->call('download', 'sales')
            ->assertHasErrors(['ranges.sales.end'])
            ->assertNotNotified();

        $page
            ->set('ranges.sales.end', '2026-01-20')
            ->assertHasNoErrors(['ranges.sales.end']);
    }

    public function test_export_history_shows_status_progress_and_download_link_for_owner(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $other = $this->admin();

        $this->actingAs($admin, 'admin');

        $pending = ReportExportRecord::create([
            'user_id' => $admin->getKey(),
            'report_type' => 'sales',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => ReportExportStatus::Pending,
            'disk' => 'exports',
        ]);

        ReportExportRecord::create([
            'user_id' => $other->getKey(),
            'report_type' => 'profit',
            'date_from' => '2024-02-01',
            'date_to' => '2024-02-29',
            'status' => ReportExportStatus::Pending,
            'disk' => 'exports',
        ]);

        Livewire::test(ExportReports::class)
            ->assertSee('Riwayat Ekspor')
            ->assertSee('Menunggu unduhan')
            ->assertDontSee('01 Feb 2024')
            ->assertSeeHtml('wire:poll.5s');

        Storage::disk('exports')->put('penjualan_2026-10-01_2026-10-31_test.xlsx', 'xlsx');
        $pending->markCompleted('penjualan_2026-10-01_2026-10-31_test.xlsx', 1234);

        Livewire::test(ExportReports::class)
            ->assertSee('Selesai')
            ->assertSee('1.234 baris siap diunduh')
            ->assertSee('Unduh');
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
                'Bulan', 'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Kasir',
                'Tipe Pesanan', 'Metode Pembayaran', 'Status', 'Subtotal', 'Diskon', 'Total',
            ],
            ProfitExport::class => ['Tanggal', 'Jumlah Pesanan', 'Pendapatan', 'HPP', 'Laba Kotor'],
            IngredientStockExport::class => [
                'Bahan Baku', 'Stok Saat Ini', 'Ambang Stok Rendah', 'Satuan',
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
                'Bulan', 'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Kasir',
                'Tipe Pesanan', 'Metode Pembayaran', 'Status', 'Subtotal', 'Diskon', 'Total',
            ], $rows[0]);

            $this->assertSame([
                '2026-10',
                'ORD-TEST-0001',
                '2026-10-15 17:30:00',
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

    public function test_sales_export_has_three_logical_sheets_with_items_and_payment_audit_rows(): void
    {
        $this->createOrderFixture();

        $cashier = User::query()->where('name', 'Kasir Test')->firstOrFail();
        $menu = Menu::query()->where('name', 'Kopi Test')->firstOrFail();

        $payLater = Order::create([
            'order_code' => 'ORD-TEST-0002',
            'customer_name' => 'Siti Piutang',
            'cashier_id' => $cashier->id,
            'status' => 'unpaid',
            'order_type' => 'cashier',
            'payment_method' => 'pay_later',
            'total_amount' => 5000,
        ]);
        $payLater->created_at = Carbon::parse('2026-10-16 11:00:00');
        $payLater->saveQuietly();

        OrderItem::create([
            'order_id' => $payLater->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 5000,
            'cost_price' => 2000,
            'subtotal' => 5000,
        ]);

        OrderPayment::create([
            'order_id' => $payLater->id,
            'amount' => 3000,
            'payment_date' => Carbon::parse('2026-10-20 09:15:00'),
            'payment_method' => 'cash',
            'cashier_id' => $cashier->id,
            'note' => 'Cicilan pertama',
        ]);

        OrderPayment::create([
            'order_id' => $payLater->id,
            'amount' => 1000,
            'payment_date' => Carbon::parse('2026-10-21 10:00:00'),
            'payment_method' => 'transfer',
            'cashier_id' => $cashier->id,
            'note' => 'Cicilan kedua',
            'voided_at' => Carbon::parse('2026-10-22 11:30:00'),
        ]);

        $path = $this->exportToTemp(new SalesExport);

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame(['Penjualan', 'Item Pesanan', 'Pembayaran Piutang'], array_keys($sheets));

            $this->assertSame([
                'Bulan', 'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Kasir',
                'Tipe Pesanan', 'Metode Pembayaran', 'Status', 'Subtotal', 'Diskon', 'Total',
            ], $sheets['Penjualan'][0]);
            $this->assertSame([
                'Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Menu',
                'Jumlah', 'Harga Satuan', 'Subtotal',
            ], $sheets['Item Pesanan'][0]);
            $this->assertSame([
                'Kode Pesanan', 'Tanggal Pembayaran', 'Pelanggan', 'Metode Pembayaran',
                'Jumlah', 'Kasir', 'Catatan', 'Dibatalkan Pada',
            ], $sheets['Pembayaran Piutang'][0]);

            $this->assertSame('2026-10', $sheets['Penjualan'][1][0]);
            $this->assertSame('ORD-TEST-0002', $sheets['Penjualan'][2][1]);
            $this->assertSame('2026-10', $sheets['Penjualan'][2][0]);

            $this->assertContains(
                ['ORD-TEST-0001', '2026-10-15 17:30:00', 'Budi Pelanggan', 'Kopi Test', 2, 10000, 20000],
                array_slice($sheets['Item Pesanan'], 1),
            );
            $this->assertContains(
                ['ORD-TEST-0002', '2026-10-16 18:00:00', 'Siti Piutang', 'Kopi Test', 1, 5000, 5000],
                array_slice($sheets['Item Pesanan'], 1),
            );

            $this->assertContains(
                ['ORD-TEST-0002', '2026-10-20 16:15:00', 'Siti Piutang', 'Tunai', 3000, 'Kasir Test', 'Cicilan pertama', '-'],
                array_slice($sheets['Pembayaran Piutang'], 1),
            );
            $this->assertContains(
                ['ORD-TEST-0002', '2026-10-21 17:00:00', 'Siti Piutang', 'Transfer', 1000, 'Kasir Test', 'Cicilan kedua', '2026-10-22 18:30:00'],
                array_slice($sheets['Pembayaran Piutang'], 1),
            );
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
                ['Kopi Uji', 100.0, 50.0, 'Gram (g)', 1, '2026-12-31', 'PT Uji'],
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

        $this->assertSame(2, $this->exportedRowCount(new SalesExport), 'Satu baris pesanan dan satu baris item.');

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
     * @return array<string, list<list<mixed>>>
     */
    private function readSheets(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);

        $sheets = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(fn (Cell $cell) => $cell->getValue(), $row->getCells());
                }

                $sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $sheets;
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
