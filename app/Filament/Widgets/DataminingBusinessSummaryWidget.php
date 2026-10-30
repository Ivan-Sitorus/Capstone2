<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\DataminingSummary;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DataminingBusinessSummaryWidget extends StatsOverviewWidget
{
    use PollsActiveDataminingRun;

    protected int|array|null $columns = 4;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    protected function getStats(): array
    {
        $summary = DataminingSummary::for(DataminingPayload::run($this->runId));

        return array_map(
            fn (array $metric): Stat => Stat::make($metric['label'], $metric['value'])
                ->description($metric['description']),
            $summary['metrics'],
        );
    }
}
