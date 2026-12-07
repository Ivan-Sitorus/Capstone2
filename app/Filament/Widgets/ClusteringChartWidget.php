<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use Filament\Widgets\BarChartWidget;

class ClusteringChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Ukuran Klaster Menu';
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::CLUSTER_SIZES;
    }

    protected function dataminingRunType(): ?string
    {
        return 'clustering';
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'bar';
    }
}
