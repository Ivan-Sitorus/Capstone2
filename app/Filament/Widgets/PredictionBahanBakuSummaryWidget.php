<?php

namespace App\Filament\Widgets;

use App\Filament\Tables\Components\ColumnInfoTooltip;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class PredictionBahanBakuSummaryWidget extends TableWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function table(Table $table): Table
    {
        $run = DataminingPayload::run($this->runId) ?? DataminingRun::latestCompleted('prediction-bahan-baku');
        $horizon = DataminingPayload::summary($run)[DataminingPayload::HORIZON_KEY] ?? null;

        $forecastLabel = is_int($horizon)
            ? "Jumlah prediksi penggunaan selama {$horizon} hari ke depan."
            : 'Jumlah prediksi penggunaan pada horizon yang tersedia.';

        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->heading('Ringkasan Prediksi per Bahan Baku')
            ->records(function () use ($run) {
                $summary = DataminingPayload::tables($run)['summary_table'] ?? [];

                return collect($summary)
                    ->map(fn (array $row, int $i): array => ['__key' => $i] + $row)
                    ->all();
            })
            ->columns([
                TextColumn::make('nama_bahan_baku')->label('Bahan Baku')->searchable(),
                TextColumn::make('satuan')->label('Satuan'),
                TextColumn::make('total_forecast')->label(ColumnInfoTooltip::label('Total Forecast', $forecastLabel))->numeric(),
                TextColumn::make('avg_per_day')->label(ColumnInfoTooltip::label('Rata-rata/hari', 'Rata-rata prediksi penggunaan per hari.'))->numeric(),
                TextColumn::make('mae')->label(ColumnInfoTooltip::label('MAE', 'Mean Absolute Error: rata-rata selisih absolut prediksi vs aktual.'))->numeric(),
                TextColumn::make('rmse')->label(ColumnInfoTooltip::label('RMSE', 'Root Mean Squared Error: seperti MAE tetapi menghukum error besar lebih kuat.'))->numeric(),
                TextColumn::make('mape')->label(ColumnInfoTooltip::label('MAPE', 'Mean Absolute Percentage Error (%).'))->numeric(),
                TextColumn::make('smape')->label(ColumnInfoTooltip::label('SMAPE', 'Symmetric MAPE (%): versi MAPE yang lebih stabil.'))->numeric(),
                TextColumn::make('model')->label('Model'),
            ]);
    }
}
