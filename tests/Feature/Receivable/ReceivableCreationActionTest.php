<?php

namespace Tests\Feature\Receivable;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ReceivableCreationActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_receivable_creation_uses_the_aggregate_stock_guard_and_rolls_back(): void
    {
        $cashier = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);

        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 5, perMenu: 3);

        try {
            app(ReceivableService::class)->createReceivable([
                'cashier_id' => $cashier->id,
                'customer_name' => 'Budi',
                'items' => [
                    ['menu_id' => $latte->id, 'quantity' => 1],
                    ['menu_id' => $cappuccino->id, 'quantity' => 1],
                ],
                'paid_amount' => 0,
            ], $cashier);

            $this->fail('Combined demand above the shared ingredient stock must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('items', $e->errors());
            $this->assertStringContainsString('Stok bahan tidak mencukupi', (string) $e->errors()['items'][0]);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertEqualsWithDelta(5, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_initial_payment_failure_rolls_back_the_whole_receivable_unit(): void
    {
        $cashier = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);

        $menu = $this->menuWithStock('Kopi Susu', stock: 100, perServing: 10);

        OrderPayment::created(function (): void {
            throw new RuntimeException('forced initial payment failure');
        });

        try {
            app(ReceivableService::class)->createReceivable([
                'cashier_id' => $cashier->id,
                'customer_name' => 'Siti',
                'items' => [
                    ['menu_id' => $menu->id, 'quantity' => 2],
                ],
                'paid_amount' => 10_000,
            ], $cashier);

            $this->fail('The forced initial payment failure should abort the receivable unit.');
        } catch (RuntimeException $e) {
            $this->assertSame('forced initial payment failure', $e->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame(0, OrderPayment::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertEqualsWithDelta(100, (float) IngredientBatch::query()->sum('quantity'), 0.000001);
    }

    /**
     * @return array{Menu, Menu, Ingredient}
     */
    private function sharedStockMenus(float $stock, float $perMenu): array
    {
        $ingredient = $this->ingredientWithBatch($stock);

        $first = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Latte',
            'price' => 25_000,
            'cost_price' => 10_000,
            'status' => 'active',
        ]);

        $second = Menu::create([
            'category_id' => $first->category_id,
            'name' => 'Cappuccino',
            'price' => 25_000,
            'cost_price' => 10_000,
            'status' => 'active',
        ]);

        foreach ([$first, $second] as $menu) {
            MenuIngredient::create([
                'menu_id' => $menu->id,
                'ingredient_id' => $ingredient->id,
                'quantity_used' => $perMenu,
                'unit' => 'gram',
            ]);
        }

        return [$first, $second, $ingredient];
    }

    private function menuWithStock(string $name, float $stock, float $perServing): Menu
    {
        $ingredient = $this->ingredientWithBatch($stock);

        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 25_000,
            'cost_price' => 10_000,
            'status' => 'active',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $perServing,
            'unit' => 'gram',
        ]);

        return $menu;
    }

    private function ingredientWithBatch(float $stock): Ingredient
    {
        $ingredient = Ingredient::factory()->create([
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $stock,
            'initial_quantity' => $stock,
            'expiry_date' => null,
            'received_at' => now(),
            'payment_status' => 'paid',
        ]);

        return $ingredient;
    }
}
