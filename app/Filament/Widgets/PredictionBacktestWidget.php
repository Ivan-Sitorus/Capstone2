<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\Formatter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Ringkasan backtest dari row-set `tables.backtest` payload v2.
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
        $run = DataminingPayload::run($this->runId);
        $backtest = DataminingPayload::tables($run)['backtest'][0] ?? null;

        if (! is_array($backtest)) {
            return [];
        }

        $items = (int) ($backtest['items'] ?? 0);
        $evaluated = (int) ($backtest['evaluated'] ?? 0);
        $skipped = (int) ($backtest['skipped'] ?? 0);
        $horizon = DataminingPayload::summary($run)[DataminingPayload::HORIZON_KEY] ?? null;

        $stats = [
            Stat::make(
                is_int($horizon) ? "Backtest {$horizon} Hari" : 'Backtest',
                Formatter::number($evaluated).' / '.Formatter::number($items).' item',
            )
                ->description(
                    is_int($horizon)
                        ? "Dihitung dari {$horizon} hari terakhir data uji; bukan jaminan akurasi."
                        : 'Dihitung dari data uji historis; bukan jaminan akurasi.'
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
