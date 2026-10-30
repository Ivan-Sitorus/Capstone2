<?php

namespace App\Filament\Resources\KlasterisasiBahanBakuResource\Pages;

use App\Exceptions\QueryTooLargeException;
use App\Filament\Resources\KlasterisasiBahanBakuResource;
use App\Services\DataMiningRunner;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListKlasterisasiBahanBaku extends ListRecords
{
    protected static string $resource = KlasterisasiBahanBakuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('jalankan')
                ->label('Buat Klasterisasi Bahan Baku')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->modalHeading('Buat Klasterisasi Bahan Baku')
                ->form([
                    DatePicker::make('date_from')
                        ->label('Dari Tanggal')
                        ->required()
                        ->displayFormat('d M Y')
                        ->maxDate(now()),
                    DatePicker::make('date_to')
                        ->label('Sampai Tanggal')
                        ->required()
                        ->displayFormat('d M Y')
                        ->after('date_from')
                        ->maxDate(now()),
                ])
                ->action(function (array $data): void {
                    try {
                        app(DataMiningRunner::class)->dispatch(
                            KlasterisasiBahanBakuResource::TYPE,
                            $data['date_from'],
                            $data['date_to'],
                        );
                    } catch (QueryTooLargeException $e) {
                        // Batas rentang/mode/flag ditolak sebelum run dibuat;
                        // tampilkan pesan dan jangan kirim notifikasi sukses.
                        Notification::make()
                            ->title('Data mining tidak dapat dijalankan')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        $this->halt();
                    }
                })
                ->successNotificationTitle('Data mining dijalankan — hasil akan muncul otomatis.'),
        ];
    }
}
