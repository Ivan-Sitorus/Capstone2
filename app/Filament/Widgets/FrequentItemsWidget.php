<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\Formatter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class FrequentItemsWidget extends TableWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 1;

    public ?int $runId = null;

    protected function getTableHeading(): ?string
    {
        return 'Frequent 1-Itemsets';
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->records(function (): array {
                $run = DataminingPayload::run($this->runId);
                $rows = DataminingPayload::tables($run)['freq_1_itemsets'] ?? [];

                return collect($rows)
                    ->map(fn (array $row, int $i): array => ['__key' => $i] + $row)
                    ->all();
            })
            ->columns([
                TextColumn::make('item')->label('Menu')->searchable(),
                TextColumn::make('jumlah_kemunculan')->label('Jumlah Kemunculan')->numeric(),
                TextColumn::make('support')->label('Support')->formatStateUsing(fn ($state) => Formatter::percent((float) $state)),
            ]);
    }
}
