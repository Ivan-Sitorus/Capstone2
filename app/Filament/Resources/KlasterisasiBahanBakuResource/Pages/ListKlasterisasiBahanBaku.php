<?php

namespace App\Filament\Resources\KlasterisasiBahanBakuResource\Pages;

use App\Filament\Actions\DataminingRunAction;
use App\Filament\Resources\KlasterisasiBahanBakuResource;
use Filament\Resources\Pages\ListRecords;

class ListKlasterisasiBahanBaku extends ListRecords
{
    protected static string $resource = KlasterisasiBahanBakuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataminingRunAction::make(
                KlasterisasiBahanBakuResource::TYPE,
                'Buat Klasterisasi Bahan Baku',
                DataminingRunAction::SELECTION_INGREDIENT,
            ),
        ];
    }
}
