<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Filament\Resources\StockResource\Pages\ListStocks;
use App\Filament\Resources\StockResource\Pages\ManageBatches;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NumericRoundTripTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    public function test_menu_price_and_recipe_quantity_survive_edit_save_twice(): void
    {
        // Given a menu with price 2500 and 0,015 kg of a kg ingredient.
        $menu = $this->makeMenuWithRecipe(price: 2500, quantity: 0.015, unit: 'kg', ingredientUnit: 'kg');

        // When the edit modal is opened, it shows Indonesian formatting.
        $test = Livewire::test(ListMenus::class)
            ->mountTableAction('edit', $menu);

        $data = $test->instance()->mountedActions[0]['data'];
        $this->assertSame('2.500', $data['price']);

        $recipe = array_values($data['menuIngredients'])[0];
        $this->assertSame('0,015', $recipe['quantity_used']);

        // When it is saved twice without user changes.
        $test->callMountedTableAction()->assertHasNoFormErrors();
        $this->assertSame(2500, (int) $menu->fresh()->price);
        $this->assertEqualsWithDelta(0.015, (float) $menu->fresh()->menuIngredients()->first()->quantity_used, 0.0000001);

        $test->mountTableAction('edit', $menu->fresh());
        $test->callMountedTableAction()->assertHasNoFormErrors();

        // Then the values are unchanged (no ×1000 multiplication).
        $this->assertSame(2500, (int) $menu->fresh()->price);
        $this->assertEqualsWithDelta(0.015, (float) $menu->fresh()->menuIngredients()->first()->quantity_used, 0.0000001);
    }

    public function test_batch_quantity_survives_edit_save_twice(): void
    {
        // Given a kg ingredient batch of 0,015 kg.
        $ingredient = Ingredient::create([
            'name' => 'Bahan Batch Desimal',
            'unit' => 'kg',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);

        $batch = IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 0.015,
            'initial_quantity' => 0.015,
            'expiry_date' => now()->addDays(5)->toDateString(),
            'received_at' => now(),
            'payment_status' => 'paid',
            'total_cost' => 1000,
        ]);

        // When the batch edit modal is opened and saved twice.
        $test = Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->mountTableAction('edit', $batch);

        $this->assertSame('0,015', $test->instance()->mountedActions[0]['data']['quantity']);

        $test->callMountedTableAction()->assertHasNoFormErrors();
        $this->assertEqualsWithDelta(0.015, (float) $batch->fresh()->quantity, 0.0000001);

        $test->mountTableAction('edit', $batch->fresh());
        $test->callMountedTableAction()->assertHasNoFormErrors();

        // Then the quantity is unchanged.
        $this->assertEqualsWithDelta(0.015, (float) $batch->fresh()->quantity, 0.0000001);
    }

    public function test_low_stock_threshold_survives_edit_save_twice(): void
    {
        // Given a threshold of 12,5 kg.
        $ingredient = Ingredient::create([
            'name' => 'Bahan Ambang Stok',
            'unit' => 'kg',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 12.5,
        ]);

        // When the ingredient edit modal is opened and saved twice.
        $test = Livewire::test(ListStocks::class)
            ->mountTableAction('edit', $ingredient);

        $this->assertSame('12,50', $test->instance()->mountedActions[0]['data']['low_stock_threshold']);

        $test->callMountedTableAction()->assertHasNoFormErrors();
        $this->assertEqualsWithDelta(12.5, (float) $ingredient->fresh()->low_stock_threshold, 0.0000001);

        $test->mountTableAction('edit', $ingredient->fresh());
        $test->callMountedTableAction()->assertHasNoFormErrors();

        // Then the threshold is unchanged.
        $this->assertEqualsWithDelta(12.5, (float) $ingredient->fresh()->low_stock_threshold, 0.0000001);
    }

    private function makeMenuWithRecipe(float $price, float $quantity, string $unit, string $ingredientUnit): Menu
    {
        $category = Category::create(['name' => 'Kategori Numerik']);

        $ingredient = Ingredient::create([
            'name' => 'Bahan Numerik',
            'unit' => $ingredientUnit,
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Menu Numerik',
            'price' => $price,
            'cost_price' => 1000,
            'status' => 'active',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $quantity,
            'unit' => $unit,
        ]);

        return $menu;
    }
}
