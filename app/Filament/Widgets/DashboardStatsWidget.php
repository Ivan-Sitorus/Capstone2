<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Order;
use App\Support\Formatter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;

class DashboardStatsWidget extends StatsOverviewWidget
{
    protected int|array|null $columns = 4;

    public ?string $from = null;

    public ?string $until = null;

    private function rangeFrom(): string
    {
        return $this->from ? Carbon::parse($this->from)->toDateString() : now()->subDays(6)->toDateString();
    }

    private function rangeUntil(): string
    {
        return $this->until ? Carbon::parse($this->until)->toDateString() : now()->toDateString();
    }

    #[On('dashboard-filters-changed')]
    public function applyRange(string $from, string $until): void
    {
        $this->from = $from;
        $this->until = $until;
    }

    protected function getStats(): array
    {
        $today = today();

        // Penjualan & Transaksi memakai filter rentang
        $fromDate = $this->rangeFrom();
        $untilDate = Carbon::parse($this->rangeUntil())->endOfDay();
        // Submitted belum diterima kasir sehingga belum dihitung sebagai
        // penjualan/transaksi.
        $totalRange = (float) Order::whereBetween('created_at', [$fromDate, $untilDate])
            ->whereNotIn('status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->sum('total_amount');
        $countRange = Order::whereBetween('created_at', [$fromDate, $untilDate])
            ->whereNotIn('status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->count();

        $stokMenipis = Ingredient::query()
            ->select('id', 'name', 'low_stock_threshold')
            ->withSum('batches as total_stock', 'quantity')
            ->get()
            ->filter(fn ($ingredient) => (float) ($ingredient->total_stock ?? 0) < (float) $ingredient->low_stock_threshold)
            ->count();
        $stokExpired = IngredientBatch::query()
            ->where('quantity', '>', 0)
            ->whereDate('expiry_date', '<', today()->toDateString())
            ->distinct('ingredient_id')
            ->count('ingredient_id');

        $desc = 'Periode '.Carbon::parse($this->rangeFrom())->translatedFormat('d M Y')
              .' - '.Carbon::parse($this->rangeUntil())->translatedFormat('d M Y');

        return [
            Stat::make('Penjualan', Formatter::rupiah($totalRange))
                ->description($desc)
                ->color('success')
                ->icon('heroicon-o-banknotes'),
            Stat::make('Transaksi', Formatter::number($countRange))
                ->description($desc)
                ->color('info')
                ->icon('heroicon-o-shopping-cart'),
            Stat::make('Stok Menipis', Formatter::number($stokMenipis))
                ->description('Bahan baku di bawah peringatan stok rendah')
                ->color($stokMenipis > 0 ? 'danger' : 'success')
                ->icon('heroicon-o-exclamation-triangle'),
            Stat::make('Stok Kedaluwarsa', Formatter::number($stokExpired))
                ->description('Bahan baku dengan batch sudah kedaluwarsa')
                ->color($stokExpired > 0 ? 'danger' : 'success')
                ->icon('heroicon-o-calendar-days'),
        ];
    }
}
