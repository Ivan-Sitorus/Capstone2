<?php

namespace Tests\Feature\Cashier;

use App\Models\Category;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The cashier catalog exposes only allowlisted page sizes so the grid can
 * bound its DOM without accepting arbitrary `per_page` values.
 */
class CashierMenuPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create(['role' => 'cashier']);
    }

    private function makeMenu(): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    public function test_cashier_menu_accepts_allowlisted_page_size(): void
    {
        $this->makeMenu();

        $this->actingAs($this->cashier())
            ->get(route('kasir.order.create', ['per_page' => 40]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/CreateOrder')
                ->where('per_page', 40)
                ->has('categories'));
    }

    public function test_cashier_menu_falls_back_for_invalid_page_size(): void
    {
        $this->makeMenu();

        $this->actingAs($this->cashier())
            ->get(route('kasir.order.create', ['per_page' => 999]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('per_page', 30));
    }

    public function test_cashier_menu_uses_the_default_page_size_when_missing(): void
    {
        $this->makeMenu();

        $this->actingAs($this->cashier())
            ->get(route('kasir.order.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('per_page', 30));
    }
}
