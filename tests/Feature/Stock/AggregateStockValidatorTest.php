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
use App\Services\Stock\AggregateStockValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contract for aggregate ingredient demand: every order line is converted to
 * the ingredient storage unit and summed per ingredient before comparing with
 * physical stock minus active reservations.
 */
class AggregateStockValidatorTest extends TestCase
{
    use RefreshDatabase;

    private AggregateStockValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = app(AggregateStockValidator::class);
    }

    public function test_two_menus_sharing_an_ingredient_pass_individually_but_fail_together(): void
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, 5);

        $latte = $this->makeMenu('Latte');
        $cappuccino = $this->makeMenu('Cappuccino');
        $this->attachRecipe($latte, $ingredient, 3, 'liter');
        $this->attachRecipe($cappuccino, $ingredient, 3, 'liter');

        $this->assertSame([], $this->validator->shortages([$latte->id => 1]));
        $this->assertSame([], $this->validator->shortages([$cappuccino->id => 1]));

        $shortages = $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 1,
        ]);

        $this->assertCount(1, $shortages);
        $this->assertSame('Susu UHT', $shortages[0]['ingredient_name']);
        $this->assertEqualsWithDelta(6, $shortages[0]['needed'], 0.000001);
        $this->assertEqualsWithDelta(5, $shortages[0]['available'], 0.000001);
        $this->assertSame('liter', $shortages[0]['unit']);
    }

    public function test_demand_equal_to_available_stock_passes(): void
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, 6);

        $latte = $this->makeMenu('Latte');
        $cappuccino = $this->makeMenu('Cappuccino');
        $this->attachRecipe($latte, $ingredient, 3, 'liter');
        $this->attachRecipe($cappuccino, $ingredient, 3, 'liter');

        $this->assertSame([], $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 1,
        ]));
    }

    public function test_recipe_grams_are_converted_to_kilogram_storage_before_summing(): void
    {
        $ingredient = $this->makeIngredient('Krimer', 'kg');
        $this->makeBatch($ingredient, 1);

        $latte = $this->makeMenu('Latte');
        $cappuccino = $this->makeMenu('Cappuccino');
        $this->attachRecipe($latte, $ingredient, 500, 'gram');
        $this->attachRecipe($cappuccino, $ingredient, 500, 'gram');

        // 500 g + 500 g = 1 kg: exactly enough.
        $this->assertSame([], $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 1,
        ]));

        $shortages = $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 2,
        ]);

        $this->assertCount(1, $shortages);
        $this->assertEqualsWithDelta(1.5, $shortages[0]['needed'], 0.000001);
        $this->assertEqualsWithDelta(1, $shortages[0]['available'], 0.000001);
        $this->assertSame('kg', $shortages[0]['unit']);
    }

    public function test_recipe_milliliters_are_converted_to_liter_storage_before_summing(): void
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, 0.5);

        $latte = $this->makeMenu('Latte');
        $cappuccino = $this->makeMenu('Cappuccino');
        $this->attachRecipe($latte, $ingredient, 250, 'ml');
        $this->attachRecipe($cappuccino, $ingredient, 250, 'ml');

        // 250 ml + 250 ml = 0,5 L: exactly enough.
        $this->assertSame([], $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 1,
        ]));

        $shortages = $this->validator->shortages([
            $latte->id => 1,
            $cappuccino->id => 2,
        ]);

        $this->assertCount(1, $shortages);
        $this->assertEqualsWithDelta(0.75, $shortages[0]['needed'], 0.000001);
        $this->assertEqualsWithDelta(0.5, $shortages[0]['available'], 0.000001);
        $this->assertSame('liter', $shortages[0]['unit']);
    }

    public function test_active_reservations_from_another_menu_reduce_shared_ingredient_stock(): void
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, 10);

        $latte = $this->makeMenu('Latte');
        $cappuccino = $this->makeMenu('Cappuccino');
        $this->attachRecipe($latte, $ingredient, 3, 'liter');
        $this->attachRecipe($cappuccino, $ingredient, 4, 'liter');

        // A pending cappuccino order holds 4 L.
        $this->makeReservation($cappuccino, 1, ReservationStatus::Active, now()->addMinutes(30));

        // Latte needs 6 L; 10 L - 4 L held = 6 L, so it still fits.
        $this->assertSame([], $this->validator->shortages([$latte->id => 2]));

        // 9 L would exceed the remaining 6 L.
        $shortages = $this->validator->shortages([$latte->id => 3]);

        $this->assertCount(1, $shortages);
        $this->assertEqualsWithDelta(9, $shortages[0]['needed'], 0.000001);
        $this->assertEqualsWithDelta(6, $shortages[0]['available'], 0.000001);
    }

    public function test_expired_reservations_do_not_reduce_available_stock(): void
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, 5);

        $latte = $this->makeMenu('Latte');
        $this->attachRecipe($latte, $ingredient, 3, 'liter');

        $this->makeReservation($latte, 1, ReservationStatus::Active, now()->subMinute());

        $this->assertSame([], $this->validator->shortages([$latte->id => 1]));
    }

    private function makeMenu(string $name): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function makeIngredient(string $name, string $unit): Ingredient
    {
        return Ingredient::factory()->create([
            'name' => $name,
            'unit' => $unit,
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

    private function attachRecipe(Menu $menu, Ingredient $ingredient, float $quantityUsed, string $unit): void
    {
        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $quantityUsed,
            'unit' => $unit,
        ]);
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
}
