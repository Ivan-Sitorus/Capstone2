<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Orders\CashierOrderPlacement;
use App\Services\Orders\CustomerOrderPlacement;
use App\Services\Orders\OrderPaymentChoice;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ratchet for the request-free order use-case seam (Phase 1 seeder refactor).
 *
 * Each use case is called directly with plain data, without a Request, so a
 * seeder can reuse the same business rules as the HTTP actions.
 */
class OrderUseCaseServicesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{Menu, Ingredient}
     */
    private function makeMenu(int $servings = 5): array
    {
        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Susu Bahan',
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

        return [$menu, $ingredient];
    }

    private function draftOrder(): Order
    {
        return Order::factory()->create([
            'phone' => '081200000001',
            'status' => OrderStatus::Draft->value,
            'order_type' => 'qr',
            'payment_method' => null,
            'total_amount' => 24000,
            'cashier_id' => null,
        ]);
    }

    public function test_customer_placement_service_runs_without_a_request(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        [$menu] = $this->makeMenu(5);

        $order = app(CustomerOrderPlacement::class)->place([
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
        ]);

        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertNull($order->payment_method);
        $this->assertSame(24000, $order->total_amount);
        $this->assertSame($table->id, $order->table_id);
        $this->assertSame(1, $order->items()->count());

        $reservation = StockReservation::query()->where('order_id', $order->id)->sole();
        $this->assertSame(ReservationStatus::Active, $reservation->status);
        $this->assertSame(2, $reservation->quantity);

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
        $this->assertContains(
            (string) $order->id,
            array_map('strval', (array) session(CustomerSession::ORDERS_KEY, [])),
        );
    }

    public function test_cashier_placement_service_runs_without_a_request(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        [$menu, $ingredient] = $this->makeMenu(5);

        $order = app(CashierOrderPlacement::class)->place([
            'payment_method' => 'cash',
            'customer_name' => 'Budi',
            'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
        ], $cashier->id);

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(PaymentMethod::Cash, $order->payment_method);
        $this->assertSame($cashier->id, $order->cashier_id);
        $this->assertSame(24000, $order->total_amount);
        $this->assertSame(1, $order->items()->count());
        $this->assertEqualsWithDelta(3, (float) $ingredient->batches()->sum('quantity'), 0.000001);
    }

    public function test_payment_choice_service_confirms_cash_without_a_request(): void
    {
        $order = $this->draftOrder();
        $choice = app(OrderPaymentChoice::class);

        $orderCode = $choice->chooseCash($order);

        $this->assertIsString($orderCode);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Cash, $fresh->payment_method);
        $this->assertSame($orderCode, $fresh->order_code);

        $this->assertNull($choice->chooseCash($fresh));
    }

    public function test_payment_choice_service_confirms_qris_without_a_request(): void
    {
        $order = $this->draftOrder();
        $choice = app(OrderPaymentChoice::class);

        $confirmed = $choice->chooseQris($order);

        $this->assertInstanceOf(Order::class, $confirmed);
        $this->assertSame(OrderStatus::Submitted, $confirmed->status);
        $this->assertSame(PaymentMethod::Qris, $confirmed->payment_method);
        $this->assertNull($choice->chooseQris($confirmed));
    }
}
