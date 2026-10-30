<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MenuAvailabilityWarningTest extends TestCase
{
    use RefreshDatabase;

    private function makeMenu(float $servings, string $status = 'inactive'): Menu
    {
        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => $status,
        ]);

        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Bubuk',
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

    public function test_admin_table_shows_habis_badge_for_unavailable_menu(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $menu = $this->makeMenu(0);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$menu])
            ->assertTableColumnExists('stock_status')
            ->assertTableColumnStateSet('stock_status', 'Habis', $menu);
    }

    public function test_admin_cannot_activate_menu_with_zero_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $menu = $this->makeMenu(0);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$menu])
            ->assertTableActionDisabled(['toggle_status'], $menu);
    }

    public function test_admin_can_activate_menu_when_stock_exists(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $menu = $this->makeMenu(5);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$menu])
            ->assertTableColumnStateSet('stock_status', 'Stok menipis', $menu)
            ->assertTableActionEnabled(['toggle_status'], $menu);
    }
}
