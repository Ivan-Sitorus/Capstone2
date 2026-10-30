<?php

namespace Tests\Feature\Order;

use App\Exceptions\MenuUnavailableException;
use App\Models\Menu;
use App\Models\Order;
use App\Services\Orders\OrderLineBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrderLineBuilderTest extends TestCase
{
    use RefreshDatabase;

    private OrderLineBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new OrderLineBuilder;
    }

    private function menu(array $attributes = []): Menu
    {
        return Menu::factory()->create(array_merge([
            'price' => 25000,
            'cost_price' => 10000,
            'discounted_price' => null,
            'status' => 'active',
        ], $attributes));
    }

    public function test_it_builds_rows_quantities_and_total_from_locked_menus(): void
    {
        $order = Order::factory()->create();
        $menu = $this->menu();

        $result = $this->builder->build(
            $order,
            [
                ['menu_id' => $menu->id, 'quantity' => 2],
                ['menu_id' => $menu->id, 'quantity' => 1],
            ],
            fn (Menu $resolved): int => $resolved->price,
        );

        $this->assertSame([$menu->id => 3], $result['quantities']);
        $this->assertSame(75000, $result['total']);
        $this->assertCount(2, $result['rows']);

        $this->assertSame($order->id, $result['rows'][0]['order_id']);
        $this->assertSame(0, $result['rows'][0]['item_position']);
        $this->assertSame(2, $result['rows'][0]['quantity']);
        $this->assertSame(25000, $result['rows'][0]['unit_price']);
        $this->assertSame(10000, $result['rows'][0]['cost_price']);
        $this->assertSame(50000, $result['rows'][0]['subtotal']);
        $this->assertSame(1, $result['rows'][1]['item_position']);
        $this->assertSame(25000, $result['rows'][1]['subtotal']);
    }

    public function test_pricing_callback_can_use_item_specific_price_type(): void
    {
        $order = Order::factory()->create();
        $menu = $this->menu(['price' => 25000, 'discounted_price' => 20000]);

        $result = $this->builder->build(
            $order,
            [['menu_id' => $menu->id, 'quantity' => 2, 'price_type' => 'discount']],
            fn (Menu $resolved, array $item): int => ($item['price_type'] ?? 'normal') === 'discount'
                ? (int) $resolved->discounted_price
                : (int) $resolved->price,
        );

        $this->assertSame(20000, $result['rows'][0]['unit_price']);
        $this->assertSame(40000, $result['total']);
    }

    public function test_inactive_or_missing_menu_is_rejected(): void
    {
        $order = Order::factory()->create();
        $inactive = $this->menu(['status' => 'inactive']);

        try {
            $this->builder->build(
                $order,
                [['menu_id' => $inactive->id, 'quantity' => 1]],
                fn (Menu $resolved): int => $resolved->price,
            );

            $this->fail('Menu nonaktif seharusnya ditolak.');
        } catch (MenuUnavailableException $e) {
            $this->assertSame('Menu '.$inactive->name.' tidak tersedia.', $e->getMessage());
        }

        $this->expectException(MenuUnavailableException::class);
        $this->expectExceptionMessage('Menu #999999 tidak tersedia.');

        $this->builder->build(
            $order,
            [['menu_id' => 999999, 'quantity' => 1]],
            fn (Menu $resolved): int => $resolved->price,
        );
    }

    public function test_optional_positive_quantity_guard_rejects_zero(): void
    {
        $order = Order::factory()->create();
        $menu = $this->menu();

        try {
            $this->builder->build(
                $order,
                [['menu_id' => $menu->id, 'quantity' => 0]],
                fn (Menu $resolved): int => $resolved->price,
                requirePositiveQuantity: true,
            );

            $this->fail('Jumlah nol seharusnya ditolak saat guard aktif.');
        } catch (ValidationException $e) {
            $this->assertSame(['items' => ['Jumlah item minimal 1.']], $e->errors());
        }
    }
}
