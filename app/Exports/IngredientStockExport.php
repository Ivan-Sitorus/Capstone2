<?php

namespace App\Exports;

use App\Enums\Unit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class IngredientStockExport extends AbstractXlsxExport
{
    /**
     * Laporan ini snapshot stok saat ini, bukan deret waktu, sehingga semua
     * baris masuk ke satu worksheet dan tidak dipecah per bulan.
     */
    protected string $emptySheetTitle = 'Stok';

    /**
     * @return iterable<string, iterable<int, array<int, mixed>>>
     */
    protected function sheetSources(string $startDate, string $endDate): iterable
    {
        yield 'Stok' => $this->rowsForPeriod($startDate, $endDate);
    }

    public function headers(): array
    {
        return [
            'Bahan Baku',
            'Stok Saat Ini',
            'Ambang Stok Rendah',
            'Satuan',
            'Jumlah Batch',
            'Kedaluwarsa Terdekat',
            'Pemasok',
        ];
    }

    public function countRows(string $startDate, string $endDate): int
    {
        // Snapshot stok: satu baris per bahan baku aktif, terlepas dari
        // rentang tanggal yang dipilih.
        return DB::table('ingredients')
            ->whereNull('deleted_at')
            ->count();
    }

    protected function rowsForPeriod(string $periodStart, string $periodEnd): iterable
    {
        // Laporan ini adalah snapshot stok saat ini; rentang tanggal tidak
        // mengubah angka stok, tetapi kartu tetap meminta rentang yang valid.
        $query = DB::table('ingredients as i')
            ->leftJoin('ingredient_batches as b', function ($join): void {
                $join->on('b.ingredient_id', '=', 'i.id')
                    ->whereNull('b.deleted_at')
                    ->where('b.quantity', '>', 0);
            })
            ->whereNull('i.deleted_at')
            ->select([
                'i.id as id',
                'i.name',
                'i.unit',
                'i.low_stock_threshold',
            ])
            ->selectRaw('COALESCE(SUM(b.quantity), 0) AS current_stock')
            ->selectRaw('COUNT(b.id) AS batch_count')
            ->selectRaw('MIN(b.expiry_date) AS nearest_expiry')
            ->selectRaw('(SELECT b2.supplier_name FROM ingredient_batches b2 WHERE b2.ingredient_id = i.id AND b2.deleted_at IS NULL AND b2.supplier_name IS NOT NULL ORDER BY COALESCE(b2.received_at, b2.created_at) DESC, b2.id DESC LIMIT 1) AS supplier_name')
            ->groupBy('i.id', 'i.name', 'i.unit', 'i.low_stock_threshold')
            ->orderBy('i.name');

        foreach ($query->cursor() as $row) {
            yield [
                (string) $row->name,
                round((float) $row->current_stock, 3),
                $row->low_stock_threshold === null ? '' : round((float) $row->low_stock_threshold, 3),
                Unit::tryFrom((string) $row->unit)?->label() ?? (string) $row->unit,
                (int) $row->batch_count,
                $row->nearest_expiry ? Carbon::parse($row->nearest_expiry)->toDateString() : '',
                $row->supplier_name ?: '',
            ];
        }
    }
}
