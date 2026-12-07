<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class DataminingPreprocessingLogsWidget extends TableWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    protected function getTableHeading(): ?string
    {
        return 'Tahapan Preprocessing';
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->records(function (): array {
                $run = DataminingPayload::run($this->runId);
                $logs = DataminingPayload::tables($run)['preprocessing_logs'] ?? [];

                return collect($logs)
                    ->map(fn (array $row, int $i): array => ['__key' => $i] + $row)
                    ->all();
            })
            ->columns([
                TextColumn::make('tahap')->label('Tahap'),
                TextColumn::make('detail')->label('Detail')->wrap(),
            ]);
    }
}
