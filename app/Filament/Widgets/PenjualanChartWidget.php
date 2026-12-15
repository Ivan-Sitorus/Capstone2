<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Filament\Support\ChartPalette;
use App\Models\Order;
use App\Support\BusinessTime;
use Filament\Support\RawJs;
use Filament\Widgets\LineChartWidget;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;

class PenjualanChartWidget extends LineChartWidget
{
    protected int|string|array $columnSpan = 2;

    public ?string $from = null;

    public ?string $until = null;

    private function rangeFrom(): string
    {
        return $this->from ?? BusinessTime::nowDisplay()->subDays(6)->toDateString();
    }

    private function rangeUntil(): string
    {
        return $this->until ?? BusinessTime::nowDisplay()->toDateString();
    }

    #[On('dashboard-filters-changed')]
    public function applyRange(string $from, string $until): void
    {
        $this->from = $from;
        $this->until = $until;
        $this->cachedData = null;
    }

    public function getHeading(): string
    {
        $from = Carbon::parse($this->rangeFrom())->translatedFormat('d M Y');
        $until = Carbon::parse($this->rangeUntil())->translatedFormat('d M Y');

        return "Penjualan ({$from} - {$until})";
    }

    protected function getData(): array
    {
        $fromDate = Carbon::parse($this->rangeFrom());
        $untilDate = Carbon::parse($this->rangeUntil());
        $rangeDays = $fromDate->diffInDays($untilDate) + 1;

        $labels = [];
        for ($i = 0; $i < $rangeDays; $i++) {
            $labels[] = $fromDate->copy()->addDays($i)->translatedFormat('d M');
        }

        $current = $this->dailyTotals($fromDate->toDateString(), $untilDate->toDateString());

        $previousFrom = $fromDate->copy()->subDays($rangeDays);
        $previousUntil = $fromDate->copy()->subDay();
        $previous = $this->dailyTotals($previousFrom->toDateString(), $previousUntil->toDateString());

        return [
            'datasets' => [
                [
                    'label' => $fromDate->translatedFormat('d M Y').' - '.$untilDate->translatedFormat('d M Y'),
                    'data' => $current,
                    'borderColor' => '#3B6FD4',
                    'backgroundColor' => 'rgba(59, 111, 212, 0.1)',
                    'fill' => true,
                ],
                [
                    'label' => $previousFrom->translatedFormat('d M Y').' - '.$previousUntil->translatedFormat('d M Y'),
                    'data' => $previous,
                    'borderColor' => '#E8692A',
                    'backgroundColor' => 'rgba(232, 105, 42, 0.1)',
                    'fill' => true,
                    'borderDash' => [4, 4],
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array|RawJs|null
    {
        $nf = ChartPalette::idNumberFormat();

        return RawJs::make(<<<JS
            {
                interaction: { mode: 'index', intersect: false },
                hover: { mode: 'index', intersect: false },
                scales: {
                    y: {
                        ticks: {
                            callback: (value) => 'Rp' + {$nf}.format(value),
                        },
                    },
                },
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ctx.dataset.label + ': Rp' + {$nf}.format(ctx.parsed.y),
                        },
                    },
                },
            }
        JS);
    }

    private function dailyTotals(string $from, string $to): array
    {
        $days = [];
        $cursor = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        while ($cursor->lte($end)) {
            $days[$cursor->toDateString()] = 0.0;
            $cursor->addDay();
        }

        [$start] = BusinessTime::dayRangeForDate($from);
        [, $end] = BusinessTime::dayRangeForDate($to);

        Order::query()
            ->selectRaw(BusinessTime::localDate('created_at').' as day, sum(total_amount) as total')
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->whereNotIn('status', [
                OrderStatus::Cancelled->value,
                OrderStatus::Draft->value,
                OrderStatus::Submitted->value,
            ])
            ->groupBy('day')
            ->get()
            ->each(function ($row) use (&$days) {
                if (array_key_exists($row->day, $days)) {
                    $days[$row->day] = (float) $row->total;
                }
            });

        return array_values($days);
    }
}
