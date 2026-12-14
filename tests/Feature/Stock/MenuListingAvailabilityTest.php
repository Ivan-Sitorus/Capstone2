<?php

namespace Tests\Feature\Stock;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Katalog pelanggan dan grid kasir wajib membaca ketersediaan dari server,
 * bukan menghitung stok di browser atau memakai cache katalog yang basi.
 */
class MenuListingAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
    }

    private function makeMenuWithServings(float $servings, string $name = 'Kopi Susu'): Menu
    {
        $category = Category::create(['name' => 'Kopi']);
        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::factory()->create([
            'name' => $name.' Bahan',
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

        return $menu->fresh();
    }

    private function makeMenuWithoutRecipe(): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Non-Kopi'])->id,
            'name' => 'Air Mineral',
            'price' => 5000,
            'cost_price' => 2000,
            'status' => 'active',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function qrPayload(CafeTable $table, Menu $menu): array
    {
        return [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ];
    }

    public function test_customer_menu_exposes_server_availability(): void
    {
        $menu = $this->makeMenuWithServings(3);

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', 3)
                ->where('categories.0.menus.0.is_available', true)
                ->where('categories.0.menus.0.availability_status', 'remaining'));
    }

    public function test_customer_menu_marks_zero_stock_as_unavailable(): void
    {
        $menu = $this->makeMenuWithServings(0);

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', 0)
                ->where('categories.0.menus.0.is_available', false)
                ->where('categories.0.menus.0.availability_status', 'sold_out'));
    }

    public function test_menu_without_recipe_is_available_without_a_serving_count(): void
    {
        $menu = $this->makeMenuWithoutRecipe();

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', null)
                ->where('categories.0.menus.0.is_available', true)
                ->where('categories.0.menus.0.availability_status', 'unlimited'));
    }

    public function test_cashier_grid_exposes_server_availability(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(4);

        $this->actingAs($cashier)
            ->get(route('kasir.order.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/CreateOrder')
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', 4)
                ->where('categories.0.menus.0.is_available', true)
                ->where('categories.0.menus.0.availability_status', 'remaining'));
    }

    public function test_cashier_grid_marks_zero_stock_as_sold_out(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(0);

        $this->actingAs($cashier)
            ->get(route('kasir.order.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/CreateOrder')
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', 0)
                ->where('categories.0.menus.0.is_available', false)
                ->where('categories.0.menus.0.availability_status', 'sold_out'));
    }

    public function test_listing_reflects_availability_after_twenty_order_attempts(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.menus.0.available_servings', 5)
                ->where('categories.0.menus.0.is_available', true));

        $accepted = 0;
        $rejected = 0;

        for ($i = 0; $i < 20; $i++) {
            // Sesi berbeda per percobaan agar tiap draft dihitung sebagai
            // reservasi terpisah (bukan penggantian draft sesi yang sama).
            $this->flushSession();

            $response = $this->postJson(
                route('customer.order.store'),
                $this->qrPayload($table, $menu)
            );

            if ($response->status() === 201) {
                $accepted++;
            } elseif ($response->status() === 422) {
                $rejected++;
            }
        }

        $this->assertSame(5, $accepted);
        $this->assertSame(15, $rejected);
        $this->assertSame(5, (int) StockReservation::query()->where('status', 'active')->sum('quantity'));

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.menus.0.id', $menu->id)
                ->where('categories.0.menus.0.available_servings', 0)
                ->where('categories.0.menus.0.is_available', false)
                ->where('categories.0.menus.0.availability_status', 'sold_out'));
    }
}
