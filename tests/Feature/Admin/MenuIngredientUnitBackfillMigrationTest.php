<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\MenuIngredient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class MenuIngredientUnitBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_backfills_missing_units_and_fixes_only_cross_type_units(): void
    {
        // Given one kg ingredient and one sachet ingredient.
        $kg = $this->makeIngredient('Bahan Kg Migrasi', 'kg');
        $sachet = $this->makeIngredient('Bahan Sachet Migrasi', 'sachet');

        // Given a null unit, a cross-type unit, and a valid same-type override.
        $nullUnit = $this->makeRecipe('Menu Tanpa Satuan', $kg, null);
        $crossType = $this->makeRecipe('Menu Satuan Lintas Tipe', $sachet, 'ml');
        $sameTypeOverride = $this->makeRecipe('Menu Override Valid', $kg, 'gram');

        // When the replacement data-repair command runs.
        $this->backfill()->assertSuccessful();

        // Then the null unit is backfilled from the ingredient.
        $this->assertSame('kg', $nullUnit->fresh()->unit?->value);

        // Then only the cross-type unit is corrected.
        $this->assertSame('sachet', $crossType->fresh()->unit?->value);

        // Then the valid same-type override is preserved.
        $this->assertSame('gram', $sameTypeOverride->fresh()->unit?->value);

        // Then the quantities are not rewritten.
        $this->assertSame('1.000', $nullUnit->fresh()->quantity_used);
        $this->assertSame('1.000', $crossType->fresh()->quantity_used);
        $this->assertSame('1.000', $sameTypeOverride->fresh()->quantity_used);
    }

    public function test_migration_is_idempotent(): void
    {
        // Given a valid same-type override.
        $kg = $this->makeIngredient('Bahan Kg Idempoten', 'kg');
        $recipe = $this->makeRecipe('Menu Idempoten', $kg, 'gram');

        // When the command runs twice.
        $this->backfill()->assertSuccessful();
        $this->backfill()->assertSuccessful();

        // Then the valid override is untouched.
        $this->assertSame('gram', $recipe->fresh()->unit?->value);
    }

    private function backfill(): PendingCommand
    {
        return $this->artisan('minepos:backfill-menu-units');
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

    private function makeRecipe(string $menuName, Ingredient $ingredient, ?string $unit): MenuIngredient
    {
        $category = Category::create(['name' => $menuName.' Kategori']);

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => $menuName,
            'price' => 1000,
            'cost_price' => 500,
            'status' => 'active',
        ]);

        return MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => 1,
            'unit' => $unit,
        ]);
    }
}
