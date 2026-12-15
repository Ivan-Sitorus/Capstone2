<?php

namespace App\Observers;

use App\Models\Category;
use App\Services\Customer\CustomerMenuCatalog;
use Illuminate\Support\Facades\Cache;

class CategoryObserver
{
    public function saved(Category $category): void
    {
        $this->forgetCachedCategories();
    }

    public function deleted(Category $category): void
    {
        $this->forgetCachedCategories();
    }

    public function forceDeleted(Category $category): void
    {
        $this->forgetCachedCategories();
    }

    public function restored(Category $category): void
    {
        $this->forgetCachedCategories();
    }

    private function forgetCachedCategories(): void
    {
        // Versi baru katalog pelanggan, kunci legacy yang mungkin masih ada
        // setelah deploy, dan cache kategori halaman kasir.
        Cache::forget(CustomerMenuCatalog::CACHE_KEY);
        Cache::forget('customer_menu');
        Cache::forget('menu_categories_cashier');
    }
}
