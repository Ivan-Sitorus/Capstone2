<?php

namespace App\Services;

use App\Profiles\Profile;
use App\Support\DataminingSelection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Sidik jari deterministik untuk cache key data mining.
 *
 * Hash mencakup profil deployment, tipe run, rentang tanggal, pilihan
 * menu/bahan baku, versi pipeline, dan metadata tabel sumber (max updated_at
 * + jumlah baris). Semua nilai adalah metadata non-rahasia; API key, DSN,
 * dan isi transaksi tidak pernah masuk ke hash. Key berubah saat data sumber
 * berubah sehingga payload lama tidak dipakai.
 *
 * Transaction: no (read-only).
 * Side effects: none (read-only).
 * Caller: DataMiningRunner.
 */
class DataMiningFingerprint
{
    private const SOURCE_TABLES = [
        'clustering' => ['orders', 'order_items', 'menus'],
        'prediction' => ['orders', 'order_items', 'menus'],
        'association' => ['orders', 'order_items', 'menus'],
        'clustering-bahan-baku' => ['orders', 'order_items', 'menu_ingredients', 'ingredients'],
        'prediction-bahan-baku' => ['orders', 'order_items', 'menu_ingredients', 'ingredients'],
    ];

    public function for(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
        ?string $codeVersion = null,
    ): string {
        $version = trim((string) ($codeVersion ?? config('datamining.code_version', '3a')));

        $parts = [
            'profile='.Profile::fromConfig()->value,
            'type='.$type,
            'from='.self::text($dateFrom),
            'to='.self::text($dateTo),
            'selection='.self::encodeSelection($selection),
            'code='.($version === '' ? '3a' : $version),
        ];

        foreach (self::SOURCE_TABLES[$type] ?? ['orders', 'order_items'] as $table) {
            $parts[] = $table.':'.$this->maxUpdatedAt($table).':'.$this->rowCount($table);
        }

        return Profile::fromConfig()->value.'@'.hash('sha256', implode('|', $parts));
    }

    private static function text(?string $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? '-' : $trimmed;
    }

    private static function encodeSelection(?DataminingSelection $selection): string
    {
        if (! $selection instanceof DataminingSelection) {
            return '[]';
        }

        $ids = [
            'menus' => $selection->menuIds,
            'ingredients' => $selection->ingredientIds,
        ];

        sort($ids['menus']);
        sort($ids['ingredients']);

        return 'menus='.implode(',', $ids['menus'])
            .';ingredients='.implode(',', $ids['ingredients'])
            .';days='.$selection->horizonDays;
    }

    private function maxUpdatedAt(string $table): string
    {
        // Jangan jalankan query ke kolom yang tidak ada: sebagian driver
        // menandai transaksi aborted walaupun exception ditangkap.
        if (! Schema::hasColumn($table, 'updated_at')) {
            return '';
        }

        try {
            $value = DB::table($table)->max('updated_at');
        } catch (Throwable) {
            return '';
        }

        return $value === null ? '' : (string) $value;
    }

    private function rowCount(string $table): int
    {
        try {
            return (int) DB::table($table)->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
