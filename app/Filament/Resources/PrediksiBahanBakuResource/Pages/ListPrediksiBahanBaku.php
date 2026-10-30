<?php

namespace App\Filament\Resources\PrediksiBahanBakuResource\Pages;

use App\Filament\Actions\DataminingRunAction;
use App\Filament\Resources\PrediksiBahanBakuResource;
use Filament\Resources\Pages\ListRecords;

class ListPrediksiBahanBaku extends ListRecords
{
    protected static string $resource = PrediksiBahanBakuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataminingRunAction::make(
                PrediksiBahanBakuResource::TYPE,
                'Buat Prediksi Bahan Baku',
                DataminingRunAction::SELECTION_INGREDIENT,
                withHorizon: true,
            ),
        ];
    }
}
