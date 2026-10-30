<?php

namespace App\Filament\Resources\AsosiatifMenuResource\Pages;

use App\Filament\Actions\DataminingRunAction;
use App\Filament\Resources\AsosiatifMenuResource;
use Filament\Resources\Pages\ListRecords;

class ListAsosiatifMenu extends ListRecords
{
    protected static string $resource = AsosiatifMenuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataminingRunAction::make(
                AsosiatifMenuResource::TYPE,
                'Buat Asosiasi Menu',
            ),
        ];
    }
}
