<?php

namespace App\Filament\Resources\MenuResource\Pages;

use App\Filament\Resources\MenuResource;
use App\Services\Customer\CustomerMenuCatalog;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Cache;

class CreateMenu extends CreateRecord
{
    protected static string $resource = MenuResource::class;

    protected function afterCreate(): void
    {
        Cache::forget(CustomerMenuCatalog::CACHE_KEY);
        Cache::forget('customer_menu');
        Cache::forget('menu_categories_cashier');
    }
}
