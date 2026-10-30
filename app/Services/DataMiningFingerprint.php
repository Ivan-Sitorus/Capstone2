<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class DataMiningFingerprint
{
    private const SOURCE_TABLES = [
        'clustering' => ['orders', 'order_items', 'menus'],
        'prediction' => ['orders', 'order_items', 'menus'],
        'association' => ['orders', 'order_items', 'menus'],
        'clustering-bahan-baku' => ['orders', 'order_items', 'menu_ingredients', 'ingredients'],
        'prediction-bahan-baku' => ['orders', 'order_items', 'menu_ingredients', 'ingredients'],
    ];

    public function for(string $type): string
    {
        $parts = [];

        foreach (self::SOURCE_TABLES[$type] ?? ['orders', 'order_items'] as $table) {
            $parts[] = $table.':'.$this->maxUpdatedAt($table).':'.$this->rowCount($table);
        }

        return sha1(implode('|', $parts));
    }

    private function maxUpdatedAt(string $table): string
    {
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
