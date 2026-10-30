<?php

namespace App\Filament\Resources\PrediksiBahanBakuResource\Pages;

use App\Enums\DataminingRunStatus;
use App\Filament\Resources\PrediksiBahanBakuResource;
use App\Models\DataminingRun;
use App\Support\DataminingParameters;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;

class ViewPrediksiBahanBaku extends ViewRecord
{
    protected static string $resource = PrediksiBahanBakuResource::class;

    public function getTitle(): string
    {
        return 'Detail Prediksi Bahan Baku';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ringkasan Run')
                ->columns(4)
                ->schema([
                    TextEntry::make('created_at')
                        ->label('Waktu Run')
                        ->dateTime('d M Y, H:i:s'),
                    TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => DataminingRunStatus::tryFrom($state)?->label() ?? (string) $state)
                        ->color(fn (?string $state): string => DataminingRunStatus::tryFrom($state)?->color() ?? 'gray'),
                    TextEntry::make('rentang')
                        ->label('Rentang Data')
                        ->state(fn (): string => self::range($this->record)),
                    TextEntry::make('pilihan')
                        ->label('Item Dipilih')
                        ->state(fn (): string => DataminingParameters::selectionLabel($this->record->parameters ?? [])),
                    TextEntry::make('horizon')
                        ->label('Horizon')
                        ->state(fn (): string => DataminingParameters::horizonLabel($this->record->parameters ?? [])),
                    TextEntry::make('error')
                        ->label('Error')
                        ->default('-')
                        ->columnSpanFull(),
                ]),
            Tabs::make('Hasil Analisis')->tabs([
                Tab::make('Ringkasan Bisnis')
                    ->icon('heroicon-o-briefcase')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents(
                        PrediksiBahanBakuResource::getBusinessWidgets(),
                        ['runId' => $this->record->id],
                    )),
                Tab::make('Detail Teknis')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents(
                        PrediksiBahanBakuResource::getResultWidgets(),
                        ['runId' => $this->record->id],
                    )),
            ]),
        ]);
    }

    private static function range(DataminingRun $record): string
    {
        $from = self::formatDate($record->parameters['date_from'] ?? null);
        $to = self::formatDate($record->parameters['date_to'] ?? null);

        if (! $from && ! $to) {
            return '-';
        }

        return ($from ?? '-').' s/d '.($to ?? '-');
    }

    private static function formatDate(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (\Throwable) {
            return (string) $value;
        }

        return $date->translatedFormat('d M Y');
    }
}
