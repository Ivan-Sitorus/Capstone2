<?php

namespace App\Filament\Resources\KlasterisasiMenuResource\Pages;

use App\Filament\Actions\DataminingRunAction;
use App\Filament\Resources\KlasterisasiMenuResource;
use Filament\Resources\Pages\ListRecords;

class ListKlasterisasiMenu extends ListRecords
{
    protected static string $resource = KlasterisasiMenuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataminingRunAction::make(
                KlasterisasiMenuResource::TYPE,
                'Buat Klasterisasi Menu',
                DataminingRunAction::SELECTION_MENU,
            ),
        ];
    }
}
