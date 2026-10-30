<?php

namespace App\Filament\Widgets;

use App\Filament\Support\ChartPalette;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Filament\Support\RawJs;
use Filament\Widgets\BarChartWidget;

class AssociationChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Lift Association Rules (Top)';
    }

    protected function getData(): array
    {
        $run = DataminingPayload::run($this->runId) ?? DataminingRun::latestCompleted('association');
        $rules = $run?->payload['rules'] ?? [];

        return [
            'datasets' => [
                [
                    'label' => 'Lift',
                    'data' => array_column($rules, 'lift'),
                    'backgroundColor' => ChartPalette::colors(count($rules)),
                    'borderRadius' => 6,
                    'borderWidth' => 0,
                ],
            ],
            'labels' => array_map(
                fn ($r) => ($r['menu_pertama'] ?? '').' → '.($r['menu_kedua'] ?? ''),
                $rules
            ),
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
