<?php

namespace App\Filament\Widgets;

use App\Filament\Tables\Components\ColumnInfoTooltip;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class ClusteringBahanBakuSummaryWidget extends TableWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function table(Table $table): Table
    {
        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->heading('Hasil Clustering Bahan Baku')
            ->records(function () {
                $run = DataminingPayload::run($this->runId) ?? DataminingRun::latestCompleted('clustering-bahan-baku');
                $rows = DataminingPayload::tables($run)['table_rows'] ?? [];

                return collect($rows)
                    ->map(fn (array $row, int $i): array => ['__key' => $i] + $row)
                    ->all();
            })
            ->columns([
                TextColumn::make('Nama Bahan Baku')->label('Bahan Baku')->searchable(),
                TextColumn::make('Satuan')->label('Satuan'),
                TextColumn::make('Klaster')->label(ColumnInfoTooltip::label('Klaster', 'Kelompok hasil K-Means berdasarkan total penggunaan bahan baku.'))->badge()->color('primary'),
                TextColumn::make('Total Penggunaan')->label(ColumnInfoTooltip::label('Total Penggunaan', 'Total pemakaian bahan baku selama periode data.'))->numeric(),
            ]);
    }
}
