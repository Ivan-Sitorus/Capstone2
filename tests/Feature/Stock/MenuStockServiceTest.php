<?php

namespace Tests\Feature\Stock;

use App\Enums\ReservationStatus;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\StockReservation;
use App\Services\Stock\MenuStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MenuStockServiceTest extends TestCase
{
    use RefreshDatabase;

    private MenuStockService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new MenuStockService;
    }

    public function test_menu_with_zero_stock_has_zero_available_servings(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 0);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_zero_and_negative_batches_do_not_produce_servings(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, -5);
        $this->makeBatch($ingredient, 0);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_negative_batches_do_not_reduce_positive_stock(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10);
        $this->makeBatch($ingredient, -4);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 5],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_menu_without_recipe_is_not_limited(): void
    {
        $menu = $this->makeMenu();

        $this->assertSame(
            [$menu->id => null],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_recipe_rows_without_ingredient_are_ignored(): void
    {
        $menu = $this->makeMenu();

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => null,
            'quantity_used' => 2,
            'unit' => 'gram',
        ]);

        $this->assertSame(
            [$menu->id => null],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_expired_batch_is_excluded(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10, ['expiry_date' => now()->subDay()->toDateString()]);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_expired_batch_counts_when_expired_usage_is_allowed(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10, [
            'expiry_date' => now()->subDay()->toDateString(),
            'allow_expired_usage' => true,
        ]);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 5],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_soft_deleted_menu_is_missing_from_availability(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10);
        $this->attachRecipe($menu, $ingredient, 2);

        $menu->delete();

        $this->assertSame(
            [],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_soft_deleted_batch_is_excluded(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10)->delete();
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_soft_deleted_ingredient_contributes_no_stock(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10);
        $this->attachRecipe($menu, $ingredient, 2);

        $ingredient->delete();

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_partial_ingredient_stock_limits_availability(): void
    {
        $menu = $this->makeMenu();
        $beans = $this->makeIngredient('Kopi Bubuk');
        $milk = $this->makeIngredient('Susu Cair');
        $this->makeBatch($beans, 10);
        $this->makeBatch($milk, 6);
        $this->attachRecipe($menu, $beans, 2);
        $this->attachRecipe($menu, $milk, 3);

        $this->assertSame(
            [$menu->id => 2],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_available_servings_are_floored(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 7);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->assertSame(
            [$menu->id => 3],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_fifty_menu_lookup_uses_one_query(): void
    {
        $menuIds = [];

        for ($i = 0; $i < 50; $i++) {
            $menu = $this->makeMenu('Menu '.$i);
            $ingredient = $this->makeIngredient('Bahan '.$i);
            $this->makeBatch($ingredient, 20);
            $this->attachRecipe($menu, $ingredient, 4);
            $menuIds[] = $menu->id;
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $availability = $this->service->availableServingsForMenus($menuIds);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(50, $availability);
        $this->assertSame(5, $availability[$menuIds[0]]);
        $this->assertSame(1, $queryCount);
    }

    public function test_menu_record_batch_lookup_uses_one_query(): void
    {
        $menus = collect();

        for ($i = 0; $i < 25; $i++) {
            $menu = $this->makeMenu('Menu '.$i);
            $ingredient = $this->makeIngredient('Bahan '.$i);
            $this->makeBatch($ingredient, 20);
            $this->attachRecipe($menu, $ingredient, 4);
            $menus->push($menu->fresh());
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $availability = $this->service->availableServingsForMenuRecords($menus);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(25, $availability);
        $this->assertSame(5, $availability[$menus->first()->id]);
        $this->assertSame(1, $queryCount);
    }

    public function test_empty_menu_list_makes_no_query(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $availability = $this->service->availableServingsForMenus([]);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame([], $availability);
        $this->assertSame(0, $queryCount);
    }

    public function test_active_reservations_reduce_available_servings(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 5);
        $this->attachRecipe($menu, $ingredient, 1);

        $this->makeReservation($menu, 2, ReservationStatus::Active, now()->addMinutes(30));

        $this->assertSame(
            [$menu->id => 3],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_expired_reservations_do_not_reduce_available_servings(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 5);
        $this->attachRecipe($menu, $ingredient, 1);

        $this->makeReservation($menu, 2, ReservationStatus::Active, now()->subMinute());

        $this->assertSame(
            [$menu->id => 5],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_released_and_consumed_reservations_do_not_reduce_available_servings(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 5);
        $this->attachRecipe($menu, $ingredient, 1);

        $this->makeReservation($menu, 2, ReservationStatus::Released, now()->addMinutes(30));
        $this->makeReservation($menu, 2, ReservationStatus::Consumed, now()->addMinutes(30));

        $this->assertSame(
            [$menu->id => 5],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_reservations_cannot_make_availability_negative(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 2);
        $this->attachRecipe($menu, $ingredient, 1);

        $this->makeReservation($menu, 5, ReservationStatus::Active, now()->addMinutes(30));

        $this->assertSame(
            [$menu->id => 0],
            $this->service->availableServingsForMenus([$menu->id])
        );
    }

    public function test_decorating_categories_adds_fresh_availability_without_mutating_cached_models(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 3);
        $this->attachRecipe($menu, $ingredient, 1);

        $category = Category::with('menus')->findOrFail($menu->category_id);
        $cachedMenu = $category->menus->firstOrFail();

        $decorated = $this->service->decorateCategoriesWithAvailability(collect([$category]));
        $decoratedMenu = $decorated->firstOrFail()->menus->firstOrFail();

        $this->assertNotSame($cachedMenu, $decoratedMenu);
        $this->assertSame(3, $decoratedMenu->available_servings);
        $this->assertTrue($decoratedMenu->is_available);
        $this->assertSame(MenuStockService::AVAILABILITY_REMAINING, $decoratedMenu->availability_status);
        $this->assertNull($cachedMenu->getAttribute('available_servings'));
    }

    public function test_decorating_a_menu_without_a_recipe_marks_it_available(): void
    {
        $menu = $this->makeMenu();

        $category = Category::with('menus')->findOrFail($menu->category_id);
        $decorated = $this->service->decorateCategoriesWithAvailability(collect([$category]));
        $decoratedMenu = $decorated->firstOrFail()->menus->firstOrFail();

        $this->assertNull($decoratedMenu->available_servings);
        $this->assertTrue($decoratedMenu->is_available);
        $this->assertSame(MenuStockService::AVAILABILITY_UNLIMITED, $decoratedMenu->availability_status);
    }

    public function test_decorating_a_flat_menu_collection_adds_fresh_availability_without_mutating(): void
    {
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 3);
        $this->attachRecipe($menu, $ingredient, 1);

        $original = Menu::query()->findOrFail($menu->id);
        $decorated = $this->service->decorateMenusWithAvailability(collect([$original]));
        $decoratedMenu = $decorated->firstOrFail();

        $this->assertNotSame($original, $decoratedMenu);
        $this->assertSame(3, $decoratedMenu->available_servings);
        $this->assertTrue($decoratedMenu->is_available);
        $this->assertSame(MenuStockService::AVAILABILITY_REMAINING, $decoratedMenu->availability_status);
        $this->assertNull($original->getAttribute('available_servings'));
    }

    private function makeReservation(
        Menu $menu,
        int $quantity,
        ReservationStatus $status,
        mixed $expiresAt,
    ): StockReservation {
        return StockReservation::create([
            'order_id' => Order::factory()->create()->id,
            'menu_id' => $menu->id,
            'quantity' => $quantity,
            'status' => $status,
            'expires_at' => $expiresAt,
        ]);
    }

    private function makeMenu(string $name = 'Kopi Susu'): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function makeIngredient(string $name = 'Kopi Bubuk'): Ingredient
    {
        return Ingredient::factory()->create([
            'name' => $name,
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeBatch(Ingredient $ingredient, float $quantity, array $attributes = []): IngredientBatch
    {
        return IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'expiry_date' => null,
            'payment_status' => 'unpaid',
            ...$attributes,
        ]);
    }

    private function attachRecipe(Menu $menu, Ingredient $ingredient, float $quantityUsed): void
    {
        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $quantityUsed,
            'unit' => 'gram',
        ]);
    }
}
