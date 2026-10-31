<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerOrderQuantityLimitTest extends TestCase
{
    use RefreshDatabase;

    private const MAX_ITEM_QUANTITY = 999999;

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
    }

    private function makeMenu(): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Espresso',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function makeMenuWithStock(float $servings): Menu
    {
        $menu = $this->makeMenu();

        $ingredient = Ingredient::factory()->create([
            'name' => 'Espresso Bahan',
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

        return $menu;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(CafeTable $table, Menu $menu, int $quantity): array
    {
        return [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => $quantity]],
        ];
    }

    public function test_customer_can_order_the_maximum_quantity_for_an_unlimited_menu(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $this->postJson(
            route('customer.order.store'),
            $this->payload($table, $menu, self::MAX_ITEM_QUANTITY),
        )->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => self::MAX_ITEM_QUANTITY,
        ]);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_quantity_above_the_limit_is_rejected_with_a_human_readable_message(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $response = $this->postJson(
            route('customer.order.store'),
            $this->payload($table, $menu, self::MAX_ITEM_QUANTITY + 1),
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.quantity' => 'Jumlah per menu maksimal 999.999.',
            ])
            ->assertJsonPath('message', 'Jumlah per menu maksimal 999.999.');

        // Pelanggan tidak boleh melihat path field bertingkat di pesan apa pun.
        $messages = collect($response->json('errors'))
            ->flatten()
            ->filter(fn (mixed $message): bool => is_string($message));

        $this->assertNotEmpty($messages);
        $messages->each(function (string $message): void {
            $this->assertStringNotContainsString('items.', $message);
            $this->assertStringNotContainsString('quantity', $message);
        });
    }

    public function test_quantity_below_the_minimum_is_rejected_with_a_human_readable_message(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $this->postJson(
            route('customer.order.store'),
            $this->payload($table, $menu, 0),
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.quantity' => 'Jumlah per menu minimal 1.',
            ]);
    }

    public function test_rejected_quantity_creates_no_order_and_preserves_session_state(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $this->withSession([
            CustomerSession::TABLE_KEY => $table->id,
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => '081200000001',
            CustomerSession::ORDERS_KEY => ['424242'],
        ]);

        $this->postJson(
            route('customer.order.store'),
            $this->payload($table, $menu, self::MAX_ITEM_QUANTITY + 1),
        )->assertUnprocessable();

        // Keranjang klien tidak tersentuh: tidak ada order, item, atau hold stok.
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_reservations', 0);

        // State sesi (identitas, meja, riwayat pesanan) tetap seperti semula.
        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
        $this->assertSame('Budi', session(CustomerSession::NAME_KEY));
        $this->assertSame('081200000001', session(CustomerSession::PHONE_KEY));
        $this->assertSame(['424242'], session(CustomerSession::ORDERS_KEY));
    }

    public function test_stock_shortage_still_returns_a_clear_422(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithStock(0);

        $this->postJson(
            route('customer.order.store'),
            $this->payload($table, $menu, 1),
        )
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Stok habis')
            ->assertJsonValidationErrors(['items' => 'Stok habis']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_inertia_shares_the_same_customer_quantity_limit(): void
    {
        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('limits.customer_max_item_quantity', self::MAX_ITEM_QUANTITY)
            );
    }
}
