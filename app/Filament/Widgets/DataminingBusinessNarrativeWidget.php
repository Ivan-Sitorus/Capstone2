<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\DataminingSummary;
use Filament\Widgets\Widget;

class DataminingBusinessNarrativeWidget extends Widget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.datamining-business-narrative';

    public ?int $runId = null;

    protected function getViewData(): array
    {
        return [
            'summary' => DataminingSummary::for(DataminingPayload::run($this->runId)),
        ];
    }
}
