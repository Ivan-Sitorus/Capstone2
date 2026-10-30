<?php

namespace App\Exports;

enum ReportType: string
{
    case Sales = 'sales';
    case Profit = 'profit';
    case IngredientStock = 'ingredient_stock';
    case IngredientUsage = 'ingredient_usage';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Penjualan',
            self::Profit => 'Pendapatan & Laba',
            self::IngredientStock => 'Data Bahan Baku',
            self::IngredientUsage => 'Pemakaian Bahan Baku',
        };
    }

    public function filenamePrefix(): string
    {
        return match ($this) {
            self::Sales => 'penjualan',
            self::Profit => 'pendapatan-laba',
            self::IngredientStock => 'data-bahan-baku',
            self::IngredientUsage => 'pemakaian-bahan-baku',
        };
    }

    public function exporter(): ReportExport
    {
        return match ($this) {
            self::Sales => new SalesExport,
            self::Profit => new ProfitExport,
            self::IngredientStock => new IngredientStockExport,
            self::IngredientUsage => new IngredientUsageExport,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])
            ->all();
    }
}
