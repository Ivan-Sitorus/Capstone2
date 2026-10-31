<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MenuUnitPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    public function test_count_ingredient_unit_is_saved_and_reopened(): void
    {
        // Given a count ingredient whose unit select is disabled.
        $category = Category::create(['name' => 'Kategori Sachet']);
        $ingredient = $this->makeIngredient('Sachet Susu', 'sachet');

        // When a menu is created with that ingredient.
        $test = Livewire::test(ListMenus::class)->mountAction('create');
        $key = array_key_first($test->instance()->mountedActions[0]['data']['menuIngredients']);

        $test->fillForm([
            'name' => 'Menu Sachet',
            'category_id' => (string) $category->id,
            'price' => '2.500',
            'cost_price' => '1.000',
            'status' => 'active',
            'menuIngredients' => [
                $key => [
                    'ingredient_id' => (string) $ingredient->id,
                    'unit' => 'sachet',
                    'quantity_used' => '2',
                ],
            ],
        ])->callMountedAction()->assertHasNoFormErrors();

        // Then the disabled unit is still dehydrated and saved.
        $menu = Menu::query()->where('name', 'Menu Sachet')->firstOrFail();
        $recipe = $menu->menuIngredients()->firstOrFail();

        $this->assertSame('sachet', $recipe->unit?->value);
        $this->assertEqualsWithDelta(2.0, (float) $recipe->quantity_used, 0.0000001);

        // When the menu is reopened, the Satuan field is populated.
        $test->unmountAction();
        $test->mountTableAction('edit', $menu);

        $reopened = array_values($test->instance()->mountedActions[0]['data']['menuIngredients'])[0];
        $this->assertSame('sachet', $reopened['unit']);
        $this->assertSame('2,000', $reopened['quantity_used']);
    }

    public function test_reopening_recipe_with_null_unit_hydrates_the_ingredient_unit(): void
    {
        // Given a kg recipe row whose unit is blank (legacy data).
        $menu = $this->makeMenuWithRecipe('Menu Unit Kosong', 'kg', 'gram');
        DB::table('menu_ingredients')
            ->where('menu_id', $menu->id)
            ->update(['unit' => null]);

        // When the edit form is reopened.
        $test = Livewire::test(ListMenus::class)->mountTableAction('edit', $menu->fresh());

        // Then the Satuan field falls back to the ingredient storage unit.
        $reopened = array_values($test->instance()->mountedActions[0]['data']['menuIngredients'])[0];
        $this->assertSame('kg', $reopened['unit']);
    }

    public function test_invalid_cross_type_unit_is_rejected_and_valid_unit_updates_recipe(): void
    {
        // Given a stale cross-type unit (ml on a sachet ingredient).
        $menu = $this->makeMenuWithRecipe('Menu Satuan Rusak', 'sachet', 'ml');

        $test = Livewire::test(ListMenus::class)->mountTableAction('edit', $menu);
        $key = array_key_first($test->instance()->mountedActions[0]['data']['menuIngredients']);

        // When a tampered request keeps the cross-type unit, validation rejects it.
        $test->fillForm([
            'menuIngredients' => [
                $key => ['ingredient_id' => (string) $menu->menuIngredients()->first()->ingredient_id, 'unit' => 'ml', 'quantity_used' => '1'],
            ],
        ])->callMountedTableAction();

        $this->assertNotNull(
            $test->errors()->first('mountedActions.0.data.menuIngredients.'.$key.'.unit'),
            'A cross-type unit must be rejected by Rule::in.',
        );

        // When the user picks the correct count unit, it is saved.
        $test->fillForm([
            'menuIngredients' => [
                $key => ['ingredient_id' => (string) $menu->menuIngredients()->first()->ingredient_id, 'unit' => 'sachet', 'quantity_used' => '1'],
            ],
        ])->callMountedTableAction()->assertHasNoFormErrors();

        $this->assertSame('sachet', $menu->fresh()->menuIngredients()->first()->unit?->value);
    }

    private function makeIngredient(string $name, string $unit): Ingredient
    {
        return Ingredient::create([
            'name' => $name,
            'unit' => $unit,
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);
    }

    private function makeMenuWithRecipe(string $menuName, string $ingredientUnit, string $recipeUnit): Menu
    {
        $category = Category::create(['name' => 'Kategori Satuan']);

        $ingredient = $this->makeIngredient('Bahan Satuan', $ingredientUnit);

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => $menuName,
            'price' => 1000,
            'cost_price' => 500,
            'status' => 'active',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => 1,
            'unit' => $recipeUnit,
        ]);

        return $menu;
    }
}
