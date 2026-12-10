<?php

namespace Tests\Feature\Exports;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ExportLimitExceededException;
use App\Exports\IngredientStockExport;
use App\Exports\IngredientUsageExport;
use App\Exports\SalesExport;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;
use ZipArchive;

/**
 * Streaming export: worksheet bulanan, batas baris, index created_at,
 * dan performa ekspor setahun dengan fixture besar (50k baris).
 *
 * Ekspor sekarang sinkron: route unduhan menjalankan query berchunk lalu
 * mengalirkan XLSX langsung ke respons, tanpa job/worker/berkas tersimpan.
 */
class ExportStreamingTest extends TestCase
{
    use RefreshDatabase;

    private const PERF_ROWS = 50_000;

    public function test_export_limits_match_the_plan(): void
    {
        $this->assertSame(100000, config('limits.export_max_rows_per_sheet'));
        $this->assertSame(1000000, config('limits.export_max_file_rows'));
        $this->assertSame(30, config('limits.export_max_sheets'));
        $this->assertSame(366, config('limits.export_max_days'));
        $this->assertSame(1000, config('limits.export_chunk_size'));
        $this->assertSame(1800, config('limits.export_job_timeout'));

        $this->assertSame(100000, config('exports.max_rows'));
        $this->assertSame(3, config('exports.rate_limit_per_minute'));
    }

    public function test_date_ranged_report_is_split_into_monthly_sheets(): void
    {
        $ingredient = $this->ingredient();

        $this->insertMovements($ingredient, [
            // Batas bulan bisnis Asia/Jakarta: 31 Jan 23:59:59 WIB dan
            // 1 Feb 00:00:00 WIB, bukan tengah malam UTC.
            '2026-01-31 16:59:59',
            '2026-01-31 17:00:00',
            '2026-03-15 10:00:00',
        ]);

        $path = $this->exportToTemp(new IngredientUsageExport, '2026-01-01', '2026-03-31');

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame(['2026-01', '2026-02', '2026-03'], array_keys($sheets));

            foreach ($sheets as $name => $rows) {
                $this->assertSame(
                    (new IngredientUsageExport)->headers(),
                    $rows[0],
                    "Header worksheet {$name} harus sama dengan header laporan.",
                );
                $this->assertCount(2, $rows, "Worksheet {$name} harus berisi tepat satu baris data.");
            }

            $this->assertSame('2026-01-31', $sheets['2026-01'][1][0]);
            $this->assertSame('2026-02-01', $sheets['2026-02'][1][0]);
            $this->assertSame('2026-03-15', $sheets['2026-03'][1][0]);
        } finally {
            @unlink($path);
        }
    }

    public function test_month_above_sheet_cap_continues_on_a_new_worksheet(): void
    {
        config(['limits.export_max_rows_per_sheet' => 3]);

        $ingredient = $this->ingredient();

        $this->insertMovements($ingredient, [
            '2026-01-01 08:00:00',
            '2026-01-02 08:00:00',
            '2026-01-03 08:00:00',
            '2026-01-04 08:00:00',
            '2026-01-05 08:00:00',
        ]);

        $exporter = new IngredientUsageExport;
        $path = $this->exportToTemp($exporter, '2026-01-01', '2026-01-31');

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame(['2026-01', '2026-01 (2)'], array_keys($sheets));
            $this->assertCount(4, $sheets['2026-01']);
            $this->assertCount(3, $sheets['2026-01 (2)']);
            $this->assertSame(5, $exporter->rowCount());

            foreach ($sheets as $rows) {
                $this->assertSame((new IngredientUsageExport)->headers(), $rows[0]);
                $this->assertLessThanOrEqual(4, count($rows), 'Satu worksheet tidak boleh melebihi 3 baris data.');
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_sheet_count_limit_rejects_export_with_a_clear_message(): void
    {
        config([
            'limits.export_max_rows_per_sheet' => 1,
            'limits.export_max_sheets' => 2,
        ]);

        $ingredient = $this->ingredient();

        $this->insertMovements($ingredient, [
            '2026-01-01 08:00:00',
            '2026-02-01 08:00:00',
            '2026-03-01 08:00:00',
        ]);

        $path = tempnam(sys_get_temp_dir(), 't06_').'.xlsx';

        try {
            $this->expectException(ExportLimitExceededException::class);
            $this->expectExceptionMessage('lebih dari 2 worksheet');

            (new IngredientUsageExport)->export($path, '2026-01-01', '2026-03-31');
        } finally {
            @unlink($path);
        }
    }

    public function test_row_cap_rejects_export_before_streaming_anything(): void
    {
        Storage::fake('exports');
        config(['exports.max_rows' => 4]);

        $ingredient = $this->ingredient();
        $this->insertMovements($ingredient, [
            '2026-01-01 08:00:00',
            '2026-01-02 08:00:00',
            '2026-01-03 08:00:00',
            '2026-01-04 08:00:00',
            '2026-01-05 08:00:00',
            '2026-01-06 08:00:00',
        ]);

        $admin = $this->admin();
        $export = $this->pendingExport($admin, '2026-01-01', '2026-01-31');

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertStatus(422);
        $this->assertStringContainsString('melebihi batas 4 baris', (string) $response->getContent());
        $this->assertStringContainsString('Persempit rentang tanggal', (string) $response->getContent());
        $this->assertNull($response->headers->get('Content-Disposition'));
        $this->assertNotInstanceOf(StreamedResponse::class, $response->baseResponse);

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertStringContainsString('melebihi batas 4 baris', (string) $export->error);
        $this->assertNotNull($export->finished_at);
        $this->assertSame([], Storage::disk('exports')->allFiles(), 'Tidak boleh ada berkas parsial.');
    }

    public function test_date_range_above_366_days_is_rejected_before_streaming_anything(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $export = $this->pendingExport($admin, '2025-01-01', '2026-10-01');

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertStatus(422);
        $this->assertStringContainsString('maksimal 366 hari', (string) $response->getContent());
        $this->assertNull($response->headers->get('Content-Disposition'));

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertStringContainsString('maksimal 366 hari', (string) $export->error);
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_exactly_366_days_is_streamed_and_recorded(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $export = $this->pendingExport($admin, '2025-01-01', '2026-01-01');

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertOk()->assertDownload('pemakaian-bahan-baku_2025-01-01_2026-01-01.xlsx');
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);

        $path = $this->streamToTempFile($response);

        try {
            $sheets = $this->readSheets($path);
            $this->assertSame(['Laporan'], array_keys($sheets), 'Rentang tanpa data tetap menghasilkan satu worksheet header.');
        } finally {
            @unlink($path);
        }

        $export->refresh();

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertSame(0, $export->rows);
        $this->assertSame(ReportExport::DISK_STREAMED, $export->disk);
        $this->assertNull($export->path);
        $this->assertNotNull($export->started_at);
        $this->assertNotNull($export->finished_at);
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_snapshot_report_stays_on_a_single_worksheet(): void
    {
        $this->ingredient();

        $path = $this->exportToTemp(new IngredientStockExport, '2026-01-01', '2026-12-31');

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame(['Stok'], array_keys($sheets));
            $this->assertSame((new IngredientStockExport)->headers(), $sheets['Stok'][0]);
        } finally {
            @unlink($path);
        }
    }

    public function test_sales_export_uses_three_logical_sheets_across_a_year(): void
    {
        $this->salesOrder('ORD-YEAR-0001', '2026-01-10 09:00:00');
        $this->salesOrder('ORD-YEAR-0002', '2026-12-20 09:00:00');

        $path = $this->exportToTemp(new SalesExport, '2026-01-01', '2026-12-31');

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame(['Penjualan', 'Item Pesanan', 'Pembayaran Piutang'], array_keys($sheets));
            $this->assertCount(3, $sheets['Penjualan'], 'Header + dua pesanan pada satu sheet, bukan 12 sheet bulanan.');
            $this->assertCount(1, $sheets['Item Pesanan'], 'Sheet item tetap ada walau tanpa item.');
            $this->assertCount(1, $sheets['Pembayaran Piutang'], 'Sheet pembayaran tetap ada walau tanpa pembayaran.');
            $this->assertSame(
                ['2026-01', '2026-12'],
                array_map(fn (array $row): string => (string) $row[0], array_slice($sheets['Penjualan'], 1)),
            );
        } finally {
            @unlink($path);
        }
    }

    public function test_sales_export_splits_each_logical_sheet_at_the_row_cap(): void
    {
        config(['limits.export_max_rows_per_sheet' => 2]);

        $menu = Menu::factory()->create(['name' => 'Kopi Uji']);

        for ($index = 1; $index <= 3; $index++) {
            $order = $this->salesOrder(
                'ORD-CAP-000'.$index,
                sprintf('2026-10-%02d 09:00:00', $index),
                'pay_later',
            );

            OrderItem::create([
                'order_id' => $order->id,
                'menu_id' => $menu->id,
                'quantity' => 1,
                'unit_price' => 10000,
                'cost_price' => 4000,
                'subtotal' => 10000,
            ]);

            OrderPayment::create([
                'order_id' => $order->id,
                'amount' => 10000,
                'payment_date' => Carbon::parse(sprintf('2026-10-%02d 10:00:00', $index)),
                'payment_method' => 'cash',
            ]);
        }

        $path = $this->exportToTemp(new SalesExport, '2026-10-01', '2026-10-31');

        try {
            $sheets = $this->readSheets($path);

            $this->assertSame([
                'Penjualan',
                'Penjualan (2)',
                'Item Pesanan',
                'Item Pesanan (2)',
                'Pembayaran Piutang',
                'Pembayaran Piutang (2)',
            ], array_keys($sheets));

            $this->assertCount(3, $sheets['Penjualan']);
            $this->assertCount(2, $sheets['Penjualan (2)']);
            $this->assertCount(3, $sheets['Item Pesanan']);
            $this->assertCount(2, $sheets['Item Pesanan (2)']);
            $this->assertCount(3, $sheets['Pembayaran Piutang']);
            $this->assertCount(2, $sheets['Pembayaran Piutang (2)']);

            $this->assertSame($sheets['Penjualan'][0], $sheets['Penjualan (2)'][0]);
            $this->assertSame($sheets['Item Pesanan'][0], $sheets['Item Pesanan (2)'][0]);
            $this->assertSame($sheets['Pembayaran Piutang'][0], $sheets['Pembayaran Piutang (2)'][0]);
        } finally {
            @unlink($path);
        }
    }

    public function test_stock_movement_created_at_index_is_used_by_usage_export(): void
    {
        $ingredient = $this->ingredient();
        $this->insertManyMovements($ingredient, 5000, '2025-01-02 00:00:00', 20 * 86400);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query;
        });

        $path = $this->exportToTemp(new IngredientUsageExport, '2025-01-01', '2025-01-31');

        try {
            $movementQuery = null;

            foreach ($queries as $query) {
                $sql = str_replace(['"', '`', '[', ']'], '', strtolower((string) $query->sql));

                if (str_contains($sql, 'from stock_movements') && str_contains($sql, 'created_at')) {
                    $movementQuery = $query;
                    break;
                }
            }

            $this->assertNotNull($movementQuery, 'Ekspor harus membaca stock_movements lewat query berentang tanggal.');

            $plan = $this->queryPlan((string) $movementQuery->sql, (array) $movementQuery->bindings);

            $this->assertStringContainsString(
                'stock_movements_created_at_index',
                $plan,
                "Query ekspor harus memakai index created_at. Plan:\n{$plan}",
            );
        } finally {
            @unlink($path);
        }
    }

    public function test_50k_rows_export_streams_with_bounded_memory_and_correct_row_count(): void
    {
        Storage::fake('exports');

        $ingredient = $this->ingredient();

        $seedStarted = hrtime(true);
        $this->insertManyMovements($ingredient, self::PERF_ROWS, '2025-01-01 00:00:00', 365 * 86400);
        $seedSeconds = (hrtime(true) - $seedStarted) / 1e9;

        $admin = $this->admin();
        $export = $this->pendingExport($admin, '2025-01-01', '2025-12-31');
        $chunkSize = (int) config('limits.export_chunk_size');

        $this->assertSame(1000, $chunkSize);

        $memoryBefore = memory_get_peak_usage(true);
        $started = hrtime(true);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        try {
            $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));
            $response->assertOk()->assertDownload('pemakaian-bahan-baku_2025-01-01_2025-12-31.xlsx');

            $path = $this->streamToTempFile($response);
        } finally {
            $queryLog = DB::connection()->getQueryLog();
            DB::connection()->disableQueryLog();
        }

        $elapsed = (hrtime(true) - $started) / 1e9;
        $peakDelta = memory_get_peak_usage(true) - $memoryBefore;
        $sizeBytes = 0;

        try {
            $sheets = $this->countSheetRowsFromFile($path);
            $sizeBytes = (int) filesize($path);

            $export->refresh();

            $this->assertSame(ReportExportStatus::Completed, $export->status);
            $this->assertSame(self::PERF_ROWS, $export->rows);
            $this->assertSame(ReportExport::DISK_STREAMED, $export->disk);
            $this->assertNull($export->path);
            $this->assertNotNull($export->finished_at);

            $this->assertCount(12, $sheets, 'Rentang 365 hari harus menghasilkan 12 worksheet bulanan.');
            $this->assertSame(
                ['2025-01', '2025-02', '2025-03', '2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12'],
                array_keys($sheets),
            );

            foreach ($sheets as $name => $rows) {
                $this->assertLessThanOrEqual(100000, $rows, "Worksheet {$name} melebihi batas 100k baris.");
                $this->assertGreaterThan(
                    $chunkSize,
                    $rows,
                    "Worksheet {$name} harus melewati satu chunk agar pagination lazyById benar-benar diuji.",
                );
            }

            $this->assertSame(self::PERF_ROWS, array_sum($sheets));

            // Pagination lazyById harus berjalan per chunk (limit 1000), bukan
            // satu query per bulan yang memuat seluruh bulan ke memori. Satu
            // query tambahan adalah preflight COUNT untuk batas baris.
            $stockQueries = array_filter(
                $queryLog,
                function (array $entry): bool {
                    $sql = str_replace(['"', '`', '[', ']'], '', strtolower((string) $entry['query']));

                    return str_contains($sql, 'from stock_movements');
                },
            );

            $expectedChunks = array_sum(array_map(
                fn (int $rows): int => intdiv($rows, $chunkSize) + 1,
                $sheets,
            ));

            $this->assertSame(
                $expectedChunks + 1,
                count($stockQueries),
                'Ekspor harus membaca stock_movements per chunk 1000 baris plus satu preflight COUNT.',
            );

            $this->assertLessThan(
                128 * 1024 * 1024,
                $peakDelta,
                sprintf('Kenaikan memori %.1f MB melebihi batas 128 MB.', $peakDelta / 1048576),
            );

            $this->assertSame([], Storage::disk('exports')->allFiles(), 'Ekspor streaming tidak boleh menulis berkas.');
        } finally {
            @unlink($path);
        }

        fwrite(STDERR, sprintf(
            "\n[perf] rows=%d seed=%.1fs export=%.1fs queries=%d peak=%.1fMB size=%.1fMB\n",
            self::PERF_ROWS,
            $seedSeconds,
            $elapsed,
            count($stockQueries),
            $peakDelta / 1048576,
            $sizeBytes / 1048576,
        ));
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function salesOrder(string $code, string $createdAt, string $paymentMethod = 'cash'): Order
    {
        $order = Order::create([
            'order_code' => $code,
            'cashier_id' => null,
            'status' => $paymentMethod === 'pay_later' ? 'unpaid' : 'completed',
            'order_type' => 'cashier',
            'payment_method' => $paymentMethod,
            'total_amount' => 10000,
        ]);

        $order->created_at = Carbon::parse($createdAt);
        $order->saveQuietly();

        return $order;
    }

    private function ingredient(): Ingredient
    {
        return Ingredient::factory()->create([
            'name' => 'Kopi Uji',
            'unit' => 'gram',
            'low_stock_threshold' => 10,
            'batch_mode' => 'fefo',
        ]);
    }

    /**
     * @param  list<string>  $timestamps
     */
    private function insertMovements(Ingredient $ingredient, array $timestamps): void
    {
        foreach (array_chunk($timestamps, 1000) as $chunk) {
            $rows = array_map(fn (string $at): array => [
                'ingredient_id' => $ingredient->getKey(),
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => 'ORD-UJI',
                'created_at' => $at,
                'updated_at' => $at,
            ], $chunk);

            DB::table('stock_movements')->insert($rows);
        }
    }

    /**
     * Sebar $count baris merata pada $spanSeconds dari $start tanpa memuat
     * seluruh timestamp ke memori (dipakai uji ekspor setahun).
     */
    private function insertManyMovements(
        Ingredient $ingredient,
        int $count,
        string $start,
        int $spanSeconds,
    ): void {
        $baseTimestamp = Carbon::parse($start)->getTimestamp();
        $step = max(1, intdiv($spanSeconds, max(1, $count)));
        $chunk = [];

        for ($i = 0; $i < $count; $i++) {
            $at = date('Y-m-d H:i:s', $baseTimestamp + ($i * $step));

            $chunk[] = [
                'ingredient_id' => $ingredient->getKey(),
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => 'ORD-UJI',
                'created_at' => $at,
                'updated_at' => $at,
            ];

            if (count($chunk) === 1000) {
                DB::table('stock_movements')->insert($chunk);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    private function pendingExport(User $user, string $from, string $to): ReportExport
    {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => 'ingredient_usage',
            'date_from' => $from,
            'date_to' => $to,
            'status' => ReportExportStatus::Pending,
            'disk' => ReportExport::DISK_STREAMED,
        ]);
    }

    private function signedUrl(ReportExport $export): string
    {
        return URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(10),
            ['reportExport' => $export->getRouteKey()],
            absolute: false,
        );
    }

    private function streamToTempFile(TestResponse $response): string
    {
        $path = tempnam(sys_get_temp_dir(), 'p6_09b_').'.xlsx';
        $handle = fopen($path, 'wb');

        $this->assertNotFalse($handle);

        ob_start(function (string $buffer) use ($handle): string {
            fwrite($handle, $buffer);

            return '';
        });

        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
            fclose($handle);
        }

        return $path;
    }

    private function exportToTemp(
        IngredientUsageExport|IngredientStockExport|SalesExport $exporter,
        string $from,
        string $to,
    ): string {
        $path = tempnam(sys_get_temp_dir(), 't06_export_').'.xlsx';
        $exporter->export($path, $from, $to);

        return $path;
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
                    $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                }

                $sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $sheets;
    }

    /**
     * Hitung baris data per worksheet langsung dari XML supaya verifikasi
     * 50k baris tidak ikut memuat seluruh isi berkas ke memori.
     *
     * @return array<string, int>
     */
    private function countSheetRowsFromFile(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'Berkas XLSX harus bisa dibuka.');

        try {
            $workbook = (string) $zip->getFromName('xl/workbook.xml');
            preg_match_all('/<sheet name="([^"]+)"/', $workbook, $matches);

            $counts = [];

            foreach ($matches[1] as $index => $name) {
                $xml = (string) $zip->getFromName('xl/worksheets/sheet'.($index + 1).'.xml');
                $counts[$name] = substr_count($xml, '<row ') - 1;
            }

            return $counts;
        } finally {
            $zip->close();
        }
    }

    private function queryPlan(string $sql, array $bindings): string
    {
        $bound = $this->interpolateBindings($sql, $bindings);
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            // Dengan tabel kecil, planner PostgreSQL memilih Seq Scan.
            // Matikan seq scan agar test menguji ketersediaan index, bukan
            // ukuran tabel statistik.
            DB::statement('SET enable_seqscan = off');

            try {
                $rows = DB::select('EXPLAIN '.$bound);
            } finally {
                DB::statement('SET enable_seqscan = on');
            }
        } else {
            $rows = match ($driver) {
                'sqlite' => DB::select('EXPLAIN QUERY PLAN '.$bound),
                default => DB::select('EXPLAIN '.$bound),
            };
        }

        return implode("\n", array_map(
            fn ($row): string => implode(' ', array_map('strval', (array) $row)),
            $rows,
        ));
    }

    private function interpolateBindings(string $sql, array $bindings): string
    {
        $position = 0;

        return (string) preg_replace_callback('/\?/', function () use (&$position, $bindings): string {
            $value = $bindings[$position++] ?? null;

            if ($value === null) {
                return 'NULL';
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            return "'".str_replace("'", "''", (string) $value)."'";
        }, $sql);
    }
}
