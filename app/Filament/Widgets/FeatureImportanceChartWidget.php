<?php

namespace App\Filament\Widgets;

use App\Filament\Support\ChartPalette;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use Filament\Support\RawJs;
use Filament\Widgets\BarChartWidget;

class FeatureImportanceChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Rata-rata Weekday vs Weekend';
    }

    protected function getData(): array
    {
        $run = DataminingPayload::run($this->runId);
        $rows = $run?->payload['feature_importance'] ?? [];

        $labels = array_map(fn (array $r): string => (string) ($r['item'] ?? $r['bahan'] ?? ''), $rows);

        return [
            'datasets' => [
                [
                    'label' => 'Weekday',
                    'data' => array_map(fn (array $r): float => (float) ($r['Weekday'] ?? 0), $rows),
                    'backgroundColor' => ChartPalette::colors(count($rows)),
                    'borderWidth' => 0,
                ],
                [
                    'label' => 'Weekend',
                    'data' => array_map(fn (array $r): float => (float) ($r['Weekend'] ?? 0), $rows),
                    'backgroundColor' => '#E8692A',
                    'borderWidth' => 0,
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
                            callback: (value) => {$nf}.format(value),
                        },
                    },
                },
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ctx.dataset.label + ': ' + {$nf}.format(ctx.parsed.y),
                        },
                    },
                },
            }
        JS);
    }
}
