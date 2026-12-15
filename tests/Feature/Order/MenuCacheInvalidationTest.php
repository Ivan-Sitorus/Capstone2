<?php

namespace Tests\Feature\Order;

use App\Models\Category;
use App\Models\Menu;
use App\Services\Customer\CustomerMenuCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MenuCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private function seedMenuCacheKeys(?Menu $menu = null): void
    {
        Cache::put(CustomerMenuCatalog::CACHE_KEY, 'cached', 300);
        Cache::put('customer_menu', 'legacy', 300);
        Cache::put('menu_categories_cashier', 'cached', 300);

        if ($menu !== null) {
            Cache::put("menu_{$menu->id}", 'cached', 300);
        }
    }

    private function assertMenuCachesCleared(?Menu $menu = null): void
    {
        $this->assertFalse(Cache::has(CustomerMenuCatalog::CACHE_KEY));
        $this->assertFalse(Cache::has('customer_menu'));
        $this->assertFalse(Cache::has('menu_categories_cashier'));

        if ($menu !== null) {
            $this->assertFalse(Cache::has("menu_{$menu->id}"));
        }
    }

    public function test_menu_cache_keys_are_forgotten_when_a_menu_is_saved_or_deleted(): void
    {
        $category = Category::create(['name' => 'Kopi']);
        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);

        $this->seedMenuCacheKeys($menu);
        $menu->update(['name' => 'Kopi Susu Baru']);
        $this->assertMenuCachesCleared($menu);

        $this->seedMenuCacheKeys($menu);
        $menu->delete();
        $this->assertMenuCachesCleared($menu);
    }

    public function test_category_create_rename_delete_and_restore_refresh_catalog_immediately(): void
    {
        $kopi = Category::create(['name' => 'Kopi']);

        Cache::put(CustomerMenuCatalog::CACHE_KEY, [
            ['id' => $kopi->id, 'name' => 'Kopi', 'menu_count' => 0],
        ], 300);
        Cache::put('customer_menu', 'legacy', 300);
        Cache::put('menu_categories_cashier', 'cached', 300);

        $teh = Category::create(['name' => 'Teh']);
        $this->assertMenuCachesCleared();

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 2)
                ->where('categories.0.name', 'Kopi')
                ->where('categories.1.name', 'Teh')
            );

        $this->assertTrue(Cache::has(CustomerMenuCatalog::CACHE_KEY));
        Cache::put('customer_menu', 'legacy', 300);
        Cache::put('menu_categories_cashier', 'cached', 300);

        $teh->update(['name' => 'Teh Hijau']);
        $this->assertMenuCachesCleared();

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 2)
                ->where('categories.0.name', 'Kopi')
                ->where('categories.1.name', 'Teh Hijau')
            );

        Cache::put(CustomerMenuCatalog::CACHE_KEY, 'cached', 300);
        Cache::put('customer_menu', 'legacy', 300);
        Cache::put('menu_categories_cashier', 'cached', 300);

        $teh->delete();
        $this->assertMenuCachesCleared();

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 1)
                ->where('categories.0.name', 'Kopi')
            );

        Cache::put(CustomerMenuCatalog::CACHE_KEY, 'cached', 300);
        Cache::put('customer_menu', 'legacy', 300);
        Cache::put('menu_categories_cashier', 'cached', 300);

        $teh->restore();
        $this->assertMenuCachesCleared();

        $this->seedMenuCacheKeys();
        $teh->forceDelete();
        $this->assertMenuCachesCleared();
    }
}
