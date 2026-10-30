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
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin menu table availability must be batched: row count may not change the
 * number of queries, and filter counts must come from aggregates.
 */
class MenuTableQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    private function makeMenu(
        string $name,
        float $servings = 20,
        ?Category $category = null,
        ?Ingredient $ingredient = null,
        string $status = 'active',
    ): Menu {
        $category ??= Category::create(['name' => 'Kopi']);
        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => $status,
        ]);

        $ingredient ??= Ingredient::factory()->create([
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

        return $menu;
    }

    /**
     * @return array{0: int, 1: array<int, array<string, mixed>>}
     */
    private function countQueriesWhileRenderingTable(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(ListMenus::class)->assertOk();

        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        return [count($queryLog), $queryLog];
    }

    public function test_query_count_does_not_grow_with_row_count(): void
    {
        $this->actingAsAdmin();

        $this->makeMenu('Menu 1');
        [$singleRowQueries, $singleRowLog] = $this->countQueriesWhileRenderingTable();

        for ($i = 2; $i <= 20; $i++) {
            $this->makeMenu('Menu '.$i);
        }

        [$twentyRowQueries, $twentyRowLog] = $this->countQueriesWhileRenderingTable();

        $this->assertSame(
            $singleRowQueries,
            $twentyRowQueries,
            'Rendering 20 menu rows must not run more queries than 1 row.'.PHP_EOL
            .'Single row: '.implode(PHP_EOL, array_column($singleRowLog, 'query')).PHP_EOL
            .'Twenty rows: '.implode(PHP_EOL, array_column($twentyRowLog, 'query')),
        );
    }

    public function test_filter_options_show_counts_without_per_option_queries(): void
    {
        $this->actingAsAdmin();

        $kopi = Category::create(['name' => 'Kopi']);
        $teh = Category::create(['name' => 'Teh']);
        $bijiKopi = Ingredient::factory()->create([
            'name' => 'Biji Kopi',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);
        $daunTeh = Ingredient::factory()->create([
            'name' => 'Daun Teh',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        $this->makeMenu('Kopi Susu', 20, $kopi, $bijiKopi);
        $this->makeMenu('Kopi Hitam', 20, $kopi, $bijiKopi);
        $this->makeMenu('Teh Manis', 20, $teh, $daunTeh, 'inactive');

        Livewire::test(ListMenus::class)
            ->assertOk()
            ->assertSee('Kopi (2)')
            ->assertSee('Teh (1)')
            ->assertSee('Aktif (2)')
            ->assertSee('Nonaktif (1)')
            ->assertSee('Biji Kopi (2)')
            ->assertSee('Daun Teh (1)');
    }

    public function test_low_stock_badge_uses_menu_specific_threshold(): void
    {
        $this->actingAsAdmin();
        config(['limits.menu_low_stock_servings' => 3]);

        $menu = $this->makeMenu('Kopi Susu', 5);

        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$menu])
            ->assertTableColumnStateSet('stock_status', 'Tersedia', $menu);
    }

    public function test_default_low_stock_threshold_is_ten_servings(): void
    {
        $this->actingAsAdmin();

        $this->assertSame(10, config('limits.menu_low_stock_servings'));

        $menu = $this->makeMenu('Kopi Susu', 10);

        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$menu])
            ->assertTableColumnStateSet('stock_status', 'Stok menipis', $menu);
    }
}
