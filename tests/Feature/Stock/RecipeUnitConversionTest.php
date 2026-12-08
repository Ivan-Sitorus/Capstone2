<?php

namespace Tests\Feature\Stock;

use App\Enums\ReservationStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Services\InventoryService;
use App\Services\Stock\MenuStockService;
use App\Services\Stock\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeUnitConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_availability_converts_recipe_grams_to_kg_storage(): void
    {
        // Given 1 kg of stock and a recipe that uses 9 gram per serving.
        [$menu, $ingredient] = $this->makeMenuWithRecipe(storageUnit: 'kg', recipeUnit: 'gram', recipeQuantity: 9);
        $this->makeBatch($ingredient, 1);

        // When availability is calculated.
        $availability = app(MenuStockService::class)->availableServingsForMenus([$menu->id]);

        // Then 9 gram is 0,009 kg, so 1 kg yields 111 full servings.
        $this->assertSame([$menu->id => 111], $availability);
    }

    public function test_sale_deduction_converts_recipe_grams_to_kg_storage(): void
    {
        // Given 1 kg of stock and a recipe that uses 9 gram per serving.
        [$menu, $ingredient] = $this->makeMenuWithRecipe(storageUnit: 'kg', recipeUnit: 'gram', recipeQuantity: 9);
        $batch = $this->makeBatch($ingredient, 1);

        // When one serving is sold.
        $result = app(InventoryService::class)->decreaseStockForOrder([
            ['menu_id' => $menu->id, 'quantity' => 1],
        ]);

        // Then only 0,009 kg is deducted, not 9 kg.
        $this->assertEqualsWithDelta(0.991, (float) $batch->fresh()->quantity, 0.0000001);
        $this->assertEqualsWithDelta(0.009, $result['changes'][0]['total_deducted'], 0.0000001);
        $this->assertSame('kg', $result['changes'][0]['unit']->value);
    }

    public function test_order_validation_uses_the_same_conversion(): void
    {
        // Given a stock of 0,005 kg with a 9 gram recipe.
        [$menu, $ingredient] = $this->makeMenuWithRecipe(storageUnit: 'kg', recipeUnit: 'gram', recipeQuantity: 9);
        $this->makeBatch($ingredient, 0.005);

        // When order fulfilment is validated.
        $result = app(InventoryService::class)->canFulfillOrder([
            ['menu_id' => $menu->id, 'quantity' => 1],
        ]);

        // Then 9 gram (0,009 kg) is reported as insufficient.
        $this->assertFalse($result['can_fulfill']);
        $this->assertEqualsWithDelta(0.009, $result['insufficient_ingredients'][0]['required'], 0.0000001);
    }

    public function test_reservation_uses_the_same_conversion(): void
    {
        // Given 0,5 kg of stock, a 9 gram recipe yields 55 servings.
        [$menu, $ingredient] = $this->makeMenuWithRecipe(storageUnit: 'kg', recipeUnit: 'gram', recipeQuantity: 9);
        $this->makeBatch($ingredient, 0.5);

        $reservations = app(StockReservationService::class);
        $order = Order::factory()->create();

        // When 55 servings are reserved, the availability check passes and the
        // hold is written in servings, not in recipe grams or storage kg.
        $rows = $reservations->reserveForOrder($order, [$menu->id => 55]);

        // Then the row holds 55 servings and consumes the converted availability.
        $this->assertSame(1, $rows);
        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 55,
            'status' => ReservationStatus::Active->value,
        ]);
        $this->assertSame(
            [$menu->id => 0],
            app(MenuStockService::class)->availableServingsForMenus([$menu->id]),
        );
    }

    public function test_reservation_rejects_more_than_converted_availability(): void
    {
        // Given 0,5 kg of stock, a 9 gram recipe yields 55 servings.
        [$menu, $ingredient] = $this->makeMenuWithRecipe(storageUnit: 'kg', recipeUnit: 'gram', recipeQuantity: 9);
        $this->makeBatch($ingredient, 0.5);

        // When 56 servings are requested.
        $this->expectException(InsufficientStockException::class);

        // Then the reservation is rejected.
        app(StockReservationService::class)->ensureAvailable([$menu->id => 56]);
    }

    /**
     * @return array{Menu, Ingredient}
     */
    private function makeMenuWithRecipe(string $storageUnit, string $recipeUnit, float $recipeQuantity): array
    {
        $category = Category::create(['name' => 'Kategori Konversi']);

        $ingredient = Ingredient::create([
            'name' => 'Bahan Konversi',
            'unit' => $storageUnit,
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Menu Konversi',
            'price' => 10000,
            'cost_price' => 5000,
            'status' => 'active',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $recipeQuantity,
            'unit' => $recipeUnit,
        ]);

        return [$menu, $ingredient];
    }

    private function makeBatch(Ingredient $ingredient, float $quantity): IngredientBatch
    {
        return IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'initial_quantity' => $quantity,
            'expiry_date' => now()->addDays(5)->toDateString(),
            'received_at' => now(),
            'payment_status' => 'paid',
            'total_cost' => 1000,
        ]);
    }
}
