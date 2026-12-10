<?php

namespace App\Services\Datamining;

use App\Exceptions\QueryTooLargeException;
use App\Support\BusinessTime;
use App\Support\DataminingSelection;
use Illuminate\Support\Facades\DB;

/**
 * Query dataset bounded dari database Laravel untuk service Python.
 *
 * Tidak ada koneksi DB di service Python; semua query memakai cursor/chunk,
 * batas tanggal, dan batas baris. Tipe run di luar kontrak ditolak sebelum
 * query dijalankan.
 */
final class DatasetQuery
{
    /** Versi bentuk dataset yang dikirim ke Python. */
    public const SCHEMA_VERSION = 1;

    /**
     * Batas baris dataset per request. Laravel berhenti membaca (cursor)
     * begitu batas ini tercapai supaya service Python tidak menerima dataset
     * tak terbatas.
     */
    public const MAX_ROWS = 20_000;

    /**
     * @return array{schema_version: int, rows: list<array<string, mixed>>, total_transactions: int}
     */
    public function datasetFor(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): array {
        $selection ??= DataminingSelection::none();
        [$start, $end] = $this->dateBounds($dateFrom, $dateTo);

        $rows = match (true) {
            $type === 'association' => $this->associationDataset($start, $end),
            in_array($type, ['clustering', 'prediction'], true) => $this->orderDataset(
                $start,
                $end,
                $selection->menuIds,
            ),
            in_array($type, ['clustering-bahan-baku', 'prediction-bahan-baku'], true) => $this->ingredientDataset(
                $start,
                $end,
                $selection->ingredientIds,
            ),
            default => throw new QueryTooLargeException(
                "Tipe data mining tidak dikenal: {$type}",
            ),
        };

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'rows' => $rows,
            'total_transactions' => $this->countTransactions($start, $end),
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string} [start inclusive, end exclusive]
     */
    private function dateBounds(?string $dateFrom, ?string $dateTo): array
    {
        $start = null;

        if ($dateFrom !== null && trim($dateFrom) !== '') {
            [$startAt] = BusinessTime::dayRangeForDate(substr(trim($dateFrom), 0, 10));
            $start = $startAt->format('Y-m-d H:i:s');
        }

        $end = null;

        if ($dateTo !== null && trim($dateTo) !== '') {
            [, $endAt] = BusinessTime::dayRangeForDate(substr(trim($dateTo), 0, 10));
            $end = $endAt->format('Y-m-d H:i:s');
        }

        return [$start, $end];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderDataset(?string $start, ?string $end, array $menuIds): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menus as m', 'm.id', '=', 'oi.menu_id')
            ->where('o.status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->when($menuIds !== [], fn ($query) => $query->whereIn('m.id', $menuIds));

        $orderDate = BusinessTime::localDate('o.created_at');

        $query
            ->selectRaw(
                $orderDate.' as tanggal, m.name as nama_item, '
                .'SUM(oi.quantity) as jumlah, '
                .'SUM(oi.subtotal - (COALESCE(oi.cost_price, 0) * oi.quantity)) as keuntungan',
            )
            ->groupByRaw($orderDate.', m.name')
            ->orderByRaw($orderDate.' ASC, m.name ASC');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Nama Item' => (string) $row->nama_item,
                'Jumlah' => (float) $row->jumlah,
                'Keuntungan' => (float) $row->keuntungan,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.',
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function associationDataset(?string $start, ?string $end): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menus as m', 'm.id', '=', 'oi.menu_id')
            ->where('o.status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->orderBy('oi.id')
            ->selectRaw(BusinessTime::localDate('o.created_at').' as tanggal, o.order_code as order_id, m.name as nama_item');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Order_id' => (string) $row->order_id,
                'Nama Item' => (string) $row->nama_item,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pesanan pada rentang tanggal tersebut.',
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ingredientDataset(?string $start, ?string $end, array $ingredientIds): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menu_ingredients as mi', 'mi.menu_id', '=', 'oi.menu_id')
            ->join('ingredients as i', 'i.id', '=', 'mi.ingredient_id')
            ->where('o.status', 'completed')
            ->whereNotNull('mi.ingredient_id')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->when($ingredientIds !== [], fn ($query) => $query->whereIn('i.id', $ingredientIds));

        $orderDate = BusinessTime::localDate('o.created_at');

        $query
            ->selectRaw(
                $orderDate.' as tanggal, i.name as bahan_baku, i.unit as unit, '
                .'SUM(oi.quantity * mi.quantity_used) as jumlah_digunakan',
            )
            ->groupByRaw($orderDate.', i.id, i.name, i.unit')
            ->orderByRaw($orderDate.' ASC, i.name ASC');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Bahan_Baku' => (string) $row->bahan_baku,
                'Unit' => (string) $row->unit,
                'Jumlah_Digunakan' => (float) $row->jumlah_digunakan,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.',
            );
        }

        return $rows;
    }

    /**
     * @param  callable(object): array<string, mixed>  $map
     * @return list<array<string, mixed>>
     */
    private function rowsFromCursor($query, callable $map): array
    {
        $rows = [];

        foreach ($query->cursor() as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                throw new QueryTooLargeException(
                    'Dataset data mining melebihi batas '.self::MAX_ROWS
                    .' baris; persempit rentang tanggal atau pilihan item.',
                );
            }

            $rows[] = $map($row);
        }

        return $rows;
    }

    private function countTransactions(?string $start, ?string $end): int
    {
        return (int) DB::table('orders')
            ->where('status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('created_at', '<', $end))
            ->count('id');
    }
}
