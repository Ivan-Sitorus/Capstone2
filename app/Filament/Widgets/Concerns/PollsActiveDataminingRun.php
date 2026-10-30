<?php

namespace App\Filament\Widgets\Concerns;

use App\Support\DataminingPayload;

trait PollsActiveDataminingRun
{
    protected function getPollingInterval(): ?string
    {
        return $this->dataminingPollingInterval();
    }

    protected function dataminingPollingInterval(): ?string
    {
        $run = DataminingPayload::run($this->runId);

        if (! $run || $run->isFinished()) {
            return null;
        }

        return '5s';
    }
}
