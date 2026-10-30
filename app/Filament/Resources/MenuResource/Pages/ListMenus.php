<?php

namespace App\Filament\Resources\MenuResource\Pages;

use App\Filament\Resources\MenuResource;
use App\Support\PageSize;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMenus extends ListRecords
{
    protected static string $resource = MenuResource::class;

    /**
     * Keep the allowlisted page size in the URL as `per_page`, matching the
     * contract used by the cashier/customer catalog.
     */
    public function queryString(): array
    {
        return [
            'tableRecordsPerPage' => ['as' => PageSize::PARAMETER, 'except' => null],
        ];
    }

    public function mount(): void
    {
        // Livewire hydrates the raw query value first; normalise it through
        // PageSize before the table reads it so an invalid size never paginates.
        $this->tableRecordsPerPage = PageSize::menuFromRequest(request());

        parent::mount();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->createAnother(false)
                ->modal(),
        ];
    }
}
