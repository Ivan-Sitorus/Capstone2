<?php

namespace App\Observers;

use App\Models\Menu;
use App\Services\Customer\CustomerMenuCatalog;
use Illuminate\Support\Facades\Cache;

class MenuObserver
{
    public function saved(Menu $menu): void
    {
        $this->forgetCachedMenu($menu);
    }

    public function deleted(Menu $menu): void
    {
        // Soft delete juga memicu `deleted`; tanpa ini model di cache akan
        // tetap menganggap menu bisa dipesan setelah dihapus dari katalog.
        $this->forgetCachedMenu($menu);
    }

    private function forgetCachedMenu(Menu $menu): void
    {
        Cache::forget(CustomerMenuCatalog::CACHE_KEY);
        Cache::forget('customer_menu');
        Cache::forget('menu_categories_cashier');
        Cache::forget("menu_{$menu->id}");
    }
}
