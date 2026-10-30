<?php

namespace App\Filament\Resources\PrediksiMenuResource\Pages;

use App\Filament\Actions\DataminingRunAction;
use App\Filament\Resources\PrediksiMenuResource;
use Filament\Resources\Pages\ListRecords;

class ListPrediksiMenu extends ListRecords
{
    protected static string $resource = PrediksiMenuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataminingRunAction::make(
                PrediksiMenuResource::TYPE,
                'Buat Prediksi Menu',
                DataminingRunAction::SELECTION_MENU,
                withHorizon: true,
            ),
        ];
    }
}
