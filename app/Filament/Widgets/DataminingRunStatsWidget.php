<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\Formatter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DataminingRunStatsWidget extends StatsOverviewWidget
{
    use PollsActiveDataminingRun;

    protected int|array|null $columns = 4;

    public ?int $runId = null;

    protected function getStats(): array
    {
        $run = DataminingPayload::run($this->runId);
        $summary = DataminingPayload::summary($run);

        $stats = [];

        if (($summary['total_menu'] ?? null) !== null) {
            $stats[] = Stat::make('Jumlah Menu', Formatter::number((int) $summary['total_menu']));
        }

        if (($summary['total_ingredients'] ?? null) !== null) {
            $stats[] = Stat::make('Jumlah Bahan Baku', Formatter::number((int) $summary['total_ingredients']));
        }

        if (($summary['best_k'] ?? null) !== null) {
            $stats[] = Stat::make('K Optimal', Formatter::number((int) $summary['best_k']))
                ->description('Jumlah klaster terbaik');
        }

        if (($summary['silhouette_score'] ?? null) !== null) {
            $stats[] = Stat::make('Silhouette Score', number_format((float) $summary['silhouette_score'], 4, ',', '.'));
        }

        if (($summary['total_rules'] ?? null) !== null) {
            $stats[] = Stat::make('Jumlah Rules', Formatter::number((int) $summary['total_rules']));
        }

        if (($summary['total_transactions'] ?? null) !== null) {
            $stats[] = Stat::make('Jumlah Transaksi', Formatter::number((int) $summary['total_transactions']));
        }

        if (($summary[DataminingPayload::HORIZON_KEY] ?? null) !== null) {
            $stats[] = Stat::make('Horizon Prediksi', Formatter::number((int) $summary[DataminingPayload::HORIZON_KEY]).' hari')
                ->description('Rentang hari yang diprakirakan.');
        }

        return $stats;
    }
}
