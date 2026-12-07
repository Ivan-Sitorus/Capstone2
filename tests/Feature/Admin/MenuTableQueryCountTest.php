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
use Filament\Forms\Components\Select;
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

        /**
         * Filament 5.12 renders dynamic select options asynchronously, so the
         * labels are not part of the initial HTML anymore. `getOptionsForJs()`
         * is exactly what the browser calls when the filter dropdown opens.
         *
         * @return array{queries: int, labels: array<string, array<int, string>>}
         */
        $measureFilterOptions = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $component = Livewire::test(ListMenus::class)->assertOk();
            $table = $component->instance()->getTable();

            $labels = [];

            foreach (['category', 'status', 'ingredient'] as $filterName) {
                $field = $table->getFilter($filterName)->getForm()->getComponent('value');

                $this->assertInstanceOf(Select::class, $field);

                $labels[$filterName] = array_column($field->getOptionsForJs(), 'label');
            }

            $queryCount = count(DB::getQueryLog());
            DB::disableQueryLog();

            return ['queries' => $queryCount, 'labels' => $labels];
        };

        $initial = $measureFilterOptions();

        $this->assertSame(['Kopi (2)', 'Teh (1)'], $initial['labels']['category']);
        $this->assertSame(['Aktif (2)', 'Nonaktif (1)'], $initial['labels']['status']);
        $this->assertSame(['Biji Kopi (2)', 'Daun Teh (1)'], $initial['labels']['ingredient']);

        // Growing the category and ingredient option lists tenfold may not add a query per option.
        for ($i = 1; $i <= 18; $i++) {
            Category::create(['name' => 'Kategori '.$i]);
            Ingredient::factory()->create([
                'name' => 'Bahan '.$i,
                'unit' => 'gram',
                'batch_mode' => 'fefo',
            ]);
        }

        $grown = $measureFilterOptions();

        $this->assertCount(20, $grown['labels']['category']);
        $this->assertCount(20, $grown['labels']['ingredient']);
        $this->assertSame(
            $initial['queries'],
            $grown['queries'],
            'Filter options must be generated with aggregate queries, not one query per option.',
        );
    }

    public function test_low_stock_threshold_colors_sisa_jual_when_customized(): void
    {
        $this->actingAsAdmin();
        config(['limits.menu_low_stock_servings' => 3]);

        $column = Livewire::test(ListMenus::class)->instance()->getTable()->getColumn('available_servings');

        $this->assertSame('success', $column->getColor(5));
    }

    public function test_default_low_stock_threshold_is_ten_servings(): void
    {
        $this->actingAsAdmin();

        $this->assertSame(10, config('limits.menu_low_stock_servings'));

        $column = Livewire::test(ListMenus::class)->instance()->getTable()->getColumn('available_servings');

        $this->assertSame('warning', $column->getColor(10));
        $this->assertSame('success', $column->getColor(11));
    }
}
