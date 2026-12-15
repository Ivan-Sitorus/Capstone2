<?php

namespace Tests\Feature\Customer;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\StockReservation;
use App\Services\Customer\CustomerMenuCatalog;
use App\Support\StorageUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CustomerMenuSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(string $name = 'Kopi'): Category
    {
        return Category::create(['name' => $name]);
    }

    private function makeMenu(
        Category $category,
        string $name,
        string $status = 'active',
        ?float $servings = null,
    ): Menu {
        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => $status,
        ]);

        if ($servings !== null) {
            $ingredient = Ingredient::factory()->create([
                'name' => $name.' Bahan',
                'unit' => 'gram',
                'batch_mode' => 'fefo',
            ]);

            IngredientBatch::factory()->create([
                'ingredient_id' => $ingredient->id,
                'quantity' => $servings,
                'expiry_date' => null,
                'payment_status' => 'unpaid',
            ]);

            MenuIngredient::create([
                'menu_id' => $menu->id,
                'ingredient_id' => $ingredient->id,
                'quantity_used' => 1,
                'unit' => 'gram',
            ]);
        }

        return $menu->fresh();
    }

    public function test_snapshot_returns_only_requested_active_menus_with_availability_and_safe_shape(): void
    {
        $category = $this->makeCategory();
        $available = $this->makeMenu($category, 'Kopi Susu', servings: 3);
        $soldOut = $this->makeMenu($category, 'Espresso', servings: 0);
        $inactive = $this->makeMenu($category, 'Kopi Nonaktif', 'inactive');
        $deleted = $this->makeMenu($category, 'Kopi Dihapus');
        $deleted->delete();

        $response = $this->getJson(route('customer.menu.snapshot', [
            'ids' => implode(',', [
                $available->id,
                $soldOut->id,
                $inactive->id,
                $deleted->id,
                999999,
            ]),
        ]));

        $response->assertOk()
            ->assertJsonCount(2, 'menus')
            ->assertJsonPath('menus.0.id', $available->id)
            ->assertJsonPath('menus.0.available_servings', 3)
            ->assertJsonPath('menus.0.is_available', true)
            ->assertJsonPath('menus.0.availability_status', 'remaining')
            ->assertJsonPath('menus.1.id', $soldOut->id)
            ->assertJsonPath('menus.1.available_servings', 0)
            ->assertJsonPath('menus.1.is_available', false)
            ->assertJsonPath('menus.1.availability_status', 'sold_out');

        $response->assertJsonMissingPath('menus.0.cost_price');
        $response->assertJsonMissingPath('menus.0.menuIngredients');

        $keys = array_keys($response->json('menus.0'));
        sort($keys);
        $this->assertSame([
            'availability_status',
            'available_servings',
            'category_id',
            'discounted_price',
            'id',
            'image',
            'is_available',
            'name',
            'price',
            'status',
        ], $keys);

        // Snapshot tidak boleh menyentuh cache/query katalog kategori.
        $this->assertFalse(Cache::has(CustomerMenuCatalog::CACHE_KEY));
        $this->assertFalse(Cache::has('customer_menu'));
    }

    public function test_snapshot_serializes_images_with_the_same_media_url_rules(): void
    {
        $category = $this->makeCategory();
        $relative = $this->makeMenu($category, 'Relatif');
        $relative->update(['image' => 'menus/foo.webp']);
        $root = $this->makeMenu($category, 'Root Relative');
        $root->update(['image' => '/images/x.webp']);
        $none = $this->makeMenu($category, 'Tanpa Gambar');

        $response = $this->getJson(route('customer.menu.snapshot', [
            'ids' => implode(',', [$relative->id, $root->id, $none->id]),
        ]))->assertOk();

        $images = collect($response->json('menus'))->pluck('image', 'id')->all();

        $this->assertSame(StorageUrl::public('menus/foo.webp'), $images[$relative->id]);
        $this->assertSame('/images/x.webp', $images[$root->id]);
        $this->assertNull($images[$none->id]);
    }

    public function test_snapshot_accepts_array_ids_and_deduplicates_them(): void
    {
        $category = $this->makeCategory();
        $first = $this->makeMenu($category, 'Kopi Susu');
        $second = $this->makeMenu($category, 'Teh Melati');

        $this->getJson(route('customer.menu.snapshot', [
            'ids' => [$first->id, $first->id, $second->id],
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'menus')
            ->assertJsonPath('menus.0.id', $first->id)
            ->assertJsonPath('menus.1.id', $second->id);
    }

    public function test_snapshot_rejects_missing_invalid_or_oversized_ids_with_422(): void
    {
        $category = $this->makeCategory();
        $menu = $this->makeMenu($category, 'Kopi Susu');

        $this->getJson(route('customer.menu.snapshot'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->getJson(route('customer.menu.snapshot', ['ids' => '']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->getJson(route('customer.menu.snapshot', ['ids' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids.0');

        $this->getJson(route('customer.menu.snapshot', ['ids' => '0']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids.0');

        $this->getJson(route('customer.menu.snapshot', ['ids' => $menu->id.',abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids.1');

        $tooMany = range(1, 201);
        $this->getJson(route('customer.menu.snapshot', ['ids' => implode(',', $tooMany)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->getJson(route('customer.menu.snapshot', ['ids' => implode(',', range(1, 200))]))
            ->assertOk();
    }

    public function test_snapshot_reflects_fresh_stock_after_an_active_reservation(): void
    {
        $category = $this->makeCategory();
        $menu = $this->makeMenu($category, 'Kopi Susu', servings: 5);

        $this->getJson(route('customer.menu.snapshot', ['ids' => (string) $menu->id]))
            ->assertOk()
            ->assertJsonPath('menus.0.available_servings', 5)
            ->assertJsonPath('menus.0.is_available', true)
            ->assertJsonPath('menus.0.availability_status', 'remaining');

        StockReservation::create([
            'order_id' => Order::factory()->create()->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'status' => 'active',
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->getJson(route('customer.menu.snapshot', ['ids' => (string) $menu->id]))
            ->assertOk()
            ->assertJsonPath('menus.0.available_servings', 3)
            ->assertJsonPath('menus.0.is_available', true)
            ->assertJsonPath('menus.0.availability_status', 'remaining');
    }
}
