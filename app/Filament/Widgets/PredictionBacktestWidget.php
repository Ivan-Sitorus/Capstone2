<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\Formatter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Ringkasan backtest 7 hari dari payload prediksi T16.
 *
 * Metrik berasal dari data uji yang tidak dipakai melatih model; ini evaluasi
 * historis, bukan jaminan akurasi prediksi ke depan.
 *
 * Side effects: none.
 */
class PredictionBacktestWidget extends StatsOverviewWidget
{
    use PollsActiveDataminingRun;

    protected int|array|null $columns = 4;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    protected function getStats(): array
    {
        $backtest = DataminingPayload::payload($this->runId)['backtest'] ?? null;

        if (! is_array($backtest)) {
            return [];
        }

        $items = (int) ($backtest['items'] ?? 0);
        $evaluated = (int) ($backtest['evaluated'] ?? 0);
        $skipped = (int) ($backtest['skipped'] ?? 0);
        $horizon = (int) ($backtest['horizon_days'] ?? 7);

        $stats = [
            Stat::make(
                "Backtest {$horizon} Hari",
                Formatter::number($evaluated).' / '.Formatter::number($items).' item',
            )
                ->description(
                    'Dihitung dari '.($horizon).' hari terakhir data uji; bukan jaminan akurasi.'
                ),
        ];

        foreach ([
            'mae' => 'MAE',
            'rmse' => 'RMSE',
            'mape' => 'MAPE (%)',
            'smape' => 'SMAPE (%)',
        ] as $field => $label) {
            $value = $backtest[$field] ?? null;

            if ($value === null) {
                continue;
            }

            $stats[] = Stat::make($label, number_format((float) $value, 2, ',', '.'));
        }

        if ($skipped > 0) {
            $stats[] = Stat::make('Item Dilewati', Formatter::number($skipped))
                ->description('Data uji lebih pendek dari horizon backtest.');
        }

        return $stats;
    }
}
