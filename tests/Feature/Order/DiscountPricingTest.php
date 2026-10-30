<?php

namespace Tests\Feature\Order;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiscountPricingTest extends TestCase
{
    use RefreshDatabase;

    private function makeMenu(?int $discountedPrice): Menu
    {
        $category = Category::create(['name' => 'Kopi']);

        return Menu::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu',
            'price' => 20000,
            'cost_price' => 12000,
            'discounted_price' => $discountedPrice,
            'status' => 'active',
        ]);
    }

    private function customerOrder(Menu $menu, bool $hasDiscountAccess): Order
    {
        $table = CafeTable::create(['table_number' => random_int(1, 1000)]);

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), [
                'customer_name' => 'Budi',
                'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
                'has_discount_access' => $hasDiscountAccess,
            ])->assertCreated();

        return Order::firstOrFail();
    }

    public function test_customer_with_discount_access_is_charged_discounted_price(): void
    {
        $menu = $this->makeMenu(15000);
        $order = $this->customerOrder($menu, true);

        $this->assertSame(15000, $order->items()->firstOrFail()->unit_price);
        $this->assertSame(30000, $order->total_amount);
    }

    public function test_customer_without_discount_access_is_charged_normal_price(): void
    {
        $menu = $this->makeMenu(15000);
        $order = $this->customerOrder($menu, false);

        $this->assertSame(20000, $order->items()->firstOrFail()->unit_price);
        $this->assertSame(40000, $order->total_amount);
    }

    public function test_discount_is_not_applied_when_menu_has_no_discounted_price(): void
    {
        $menu = $this->makeMenu(null);
        $order = $this->customerOrder($menu, true);

        $this->assertSame(20000, $order->items()->firstOrFail()->unit_price);
    }

    public function test_invalid_discounted_price_is_ignored_by_the_server(): void
    {
        $menu = $this->makeMenu(20000);
        $order = $this->customerOrder($menu, true);

        $this->assertSame(20000, $order->items()->firstOrFail()->unit_price);
    }

    public function test_cashier_can_apply_the_discount_for_a_customer_with_access(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenu(15000);

        $this->actingAs($cashier)
            ->post(route('kasir.order.create.store'), [
                'payment_method' => 'cash',
                'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
                'has_discount_access' => true,
            ])
            ->assertRedirect();

        $this->assertSame(15000, Order::firstOrFail()->items()->firstOrFail()->unit_price);
    }
}
