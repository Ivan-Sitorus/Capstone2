<?php

namespace Tests\Feature\Stock;

use App\Actions\PlaceCashierOrderAction;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\StoreOrderRequest;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Stock\AggregateStockValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Order-level stock validation across both entry points. The central rule:
 * demand is summed per ingredient, so two menus that share an ingredient can
 * no longer pass separately while their combined order exceeds stock.
 */
class AggregateOrderStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_order_with_combined_demand_above_stock_creates_nothing(): void
    {
        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 5, perMenu: 3);
        $table = $this->makeTable();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, [
            ['menu_id' => $latte->id, 'quantity' => 1],
            ['menu_id' => $cappuccino->id, 'quantity' => 1],
        ]))
            ->assertStatus(422)
            ->assertJson(['message' => 'Stok habis']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertEqualsWithDelta(5, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_qr_order_with_combined_demand_equal_to_stock_succeeds(): void
    {
        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 6, perMenu: 3);
        $table = $this->makeTable();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, [
            ['menu_id' => $latte->id, 'quantity' => 1],
            ['menu_id' => $cappuccino->id, 'quantity' => 1],
        ]))->assertCreated();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertSame(2, StockReservation::query()->where('status', ReservationStatus::Active->value)->count());
        $this->assertEqualsWithDelta(6, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_cashier_order_with_combined_demand_above_stock_creates_nothing(): void
    {
        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 5, perMenu: 3);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.create.store'), $this->cashierPayload([
                ['menu_id' => $latte->id, 'quantity' => 1],
                ['menu_id' => $cappuccino->id, 'quantity' => 1],
            ]))
            ->assertStatus(422)
            ->assertJson(['message' => 'Stok habis']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertEqualsWithDelta(5, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_cashier_action_rolls_back_order_when_request_precheck_is_bypassed(): void
    {
        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 5, perMenu: 3);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier);

        // Bypass FormRequest validation so the action's own locked aggregate
        // check is the only gate. This models a race after the POS precheck.
        $request = new StoreOrderRequest(app(AggregateStockValidator::class));
        $request->replace($this->cashierPayload([
            ['menu_id' => $latte->id, 'quantity' => 1],
            ['menu_id' => $cappuccino->id, 'quantity' => 1],
        ]));

        try {
            app(PlaceCashierOrderAction::class)->handle($request);
            $this->fail('Aggregate stock validation should reject the order.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('Stok bahan tidak mencukupi', $exception->getMessage());
            $this->assertStringNotContainsString('items.', $exception->getMessage());
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertEqualsWithDelta(5, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_cashier_order_with_combined_demand_equal_to_stock_deducts_and_succeeds(): void
    {
        [$latte, $cappuccino, $ingredient] = $this->sharedStockMenus(stock: 6, perMenu: 3);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier)
            ->from(route('kasir.order.create'))
            ->post(route('kasir.order.create.store'), $this->cashierPayload([
                ['menu_id' => $latte->id, 'quantity' => 1],
                ['menu_id' => $cappuccino->id, 'quantity' => 1],
            ]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertEqualsWithDelta(0, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_repeated_qr_orders_cannot_oversell_a_shared_ingredient(): void
    {
        [$latte, $cappuccino] = $this->sharedStockMenus(stock: 10, perMenu: 3, secondMenuPerServing: 4);
        $table = $this->makeTable();

        $accepted = 0;

        for ($i = 0; $i < 20; $i++) {
            // Tiap percobaan adalah sesi pelanggan berbeda supaya draft lama
            // tidak diganti oleh aturan duplicate checkout.
            $this->flushSession();

            $menu = $i % 2 === 0 ? $latte : $cappuccino;
            $response = $this->postJson(
                route('customer.order.store'),
                $this->qrPayload($table, [['menu_id' => $menu->id, 'quantity' => 1]]),
            );

            if ($response->status() === 201) {
                $accepted++;

                continue;
            }

            $response->assertStatus(422);
        }

        $this->assertGreaterThan(0, $accepted);
        $this->assertLessThan(20, $accepted);
        $this->assertSame($accepted, Order::query()->count());

        $reservedDemand = 0.0;

        foreach (StockReservation::query()->where('status', ReservationStatus::Active->value)->get() as $reservation) {
            $recipe = MenuIngredient::query()->where('menu_id', $reservation->menu_id)->firstOrFail();
            $reservedDemand += (float) $recipe->quantity_used * (int) $reservation->quantity;
        }

        $this->assertLessThanOrEqual(10.0, $reservedDemand);
    }

    public function test_confirm_revalidates_current_stock_and_returns_indonesian_message(): void
    {
        $menu = $this->makeMenu('Kopi Susu');
        $ingredient = $this->makeIngredient('Kopi Bubuk', 'gram');
        $this->makeBatch($ingredient, 4);
        $this->attachRecipe($menu, $ingredient, 1, 'gram');

        $table = $this->makeTable();
        $this->postJson(route('customer.order.store'), $this->qrPayload($table, [
            ['menu_id' => $menu->id, 'quantity' => 2],
        ]))->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->postJson(route('customer.payment.cash', $order))->assertOk();

        $cashier = User::factory()->create(['role' => 'cashier']);

        // Customer confirmation lands in submitted; the cashier accepts it
        // into pending before it can be processed.
        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertOk();

        // Simulate a physical loss after the hold was created: the reservation
        // no longer matches reality, so confirmation must re-check the batches.
        IngredientBatch::query()
            ->where('ingredient_id', $ingredient->id)
            ->update(['quantity' => 1]);

        $response = $this->actingAs($cashier)
            ->patchJson(route('kasir.order.confirm-cash', $order));

        $response->assertStatus(409);

        $message = (string) $response->json('message');
        $this->assertStringContainsString('Stok tidak mencukupi', $message);
        $this->assertStringNotContainsString('items.', $message);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'status' => ReservationStatus::Active->value,
        ]);
        $this->assertEqualsWithDelta(1, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    /**
     * @return array{Menu, Menu, Ingredient}
     */
    private function sharedStockMenus(float $stock, float $perMenu, ?float $secondMenuPerServing = null): array
    {
        $ingredient = $this->makeIngredient('Susu UHT', 'liter');
        $this->makeBatch($ingredient, $stock);

        $first = $this->makeMenu('Latte');
        $second = $this->makeMenu('Cappuccino');
        $this->attachRecipe($first, $ingredient, $perMenu, 'liter');
        $this->attachRecipe($second, $ingredient, $secondMenuPerServing ?? $perMenu, 'liter');

        return [$first, $second, $ingredient];
    }

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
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

    private function makeBatch(Ingredient $ingredient, float $quantity): IngredientBatch
    {
        return IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'expiry_date' => null,
            'payment_status' => 'unpaid',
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

    /**
     * @param  list<array{menu_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    private function qrPayload(CafeTable $table, array $items): array
    {
        return [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => $items,
        ];
    }

    /**
     * @param  list<array{menu_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    private function cashierPayload(array $items): array
    {
        return [
            'payment_method' => 'cash',
            'customer_name' => 'Budi',
            'items' => $items,
        ];
    }
}
