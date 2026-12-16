<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Services\Customer\CustomerMenuCatalog;
use App\Support\CustomerSession;
use App\Support\StorageUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerMenuPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(string $name): Category
    {
        return Category::create(['name' => $name]);
    }

    private function makeMenu(
        Category $category,
        string $name,
        string $status = 'active',
        array $attributes = [],
    ): Menu {
        return Menu::create(array_merge([
            'category_id' => $category->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => $status,
        ], $attributes));
    }

    /**
     * @return list<string>
     */
    private function safeMenuKeys(): array
    {
        $keys = [
            'id',
            'category_id',
            'name',
            'price',
            'discounted_price',
            'image',
            'status',
            'available_servings',
            'is_available',
            'availability_status',
        ];
        sort($keys);

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $menu
     */
    private function assertSafeMenuShape(array $menu): void
    {
        $keys = array_keys($menu);
        sort($keys);

        $this->assertSame($this->safeMenuKeys(), $keys);
        $this->assertArrayNotHasKey('cost_price', $menu);
        $this->assertArrayNotHasKey('menuIngredients', $menu);
    }

    public function test_initial_page_returns_fifty_of_fifty_five_with_lightweight_categories(): void
    {
        $category = $this->makeCategory('Kopi');

        for ($i = 1; $i <= 55; $i++) {
            $this->makeMenu($category, sprintf('Menu %02d', $i));
        }

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->has('categories', 1)
                ->where('categories.0.id', $category->id)
                ->where('categories.0.name', 'Kopi')
                ->where('categories.0.menu_count', 55)
                ->missing('categories.0.menus')
                ->has('menus', 50)
                ->where('menus.0.name', 'Menu 01')
                ->where('menus.49.name', 'Menu 50')
                ->where('filters.category', null)
                ->where('filters.search', '')
                ->where('pagination.page', 1)
                ->where('pagination.per_page', 50)
                ->where('pagination.total', 55)
                ->where('pagination.has_more', true));

        $cached = Cache::get(CustomerMenuCatalog::CACHE_KEY);
        $this->assertSame([
            ['id' => $category->id, 'name' => 'Kopi', 'menu_count' => 55],
        ], $cached);
    }

    public function test_second_page_returns_the_remaining_menus_without_duplicates(): void
    {
        $category = $this->makeCategory('Kopi');

        for ($i = 1; $i <= 55; $i++) {
            $this->makeMenu($category, sprintf('Menu %02d', $i));
        }

        $first = $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('menus', 50));

        $second = $this->get(route('customer.menu', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 5)
                ->where('menus.0.name', 'Menu 51')
                ->where('menus.4.name', 'Menu 55')
                ->where('pagination.page', 2)
                ->where('pagination.total', 55)
                ->where('pagination.has_more', false));

        $firstIds = array_column($first->inertiaProps('menus'), 'id');
        $secondIds = array_column($second->inertiaProps('menus'), 'id');
        $allIds = array_merge($firstIds, $secondIds);

        $this->assertCount(55, $allIds);
        $this->assertCount(55, array_unique($allIds));
        $this->assertSame([], array_values(array_intersect($firstIds, $secondIds)));

        $this->get(route('customer.menu', ['page' => 3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 0)
                ->where('pagination.page', 3)
                ->where('pagination.total', 55)
                ->where('pagination.has_more', false));
    }

    public function test_configured_page_size_changes_pagination(): void
    {
        config(['limits.customer_menu_per_page' => 3]);

        $category = $this->makeCategory('Kopi');

        for ($i = 1; $i <= 5; $i++) {
            $this->makeMenu($category, sprintf('Menu %02d', $i));
        }

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 3)
                ->where('menus.0.name', 'Menu 01')
                ->where('menus.2.name', 'Menu 03')
                ->where('pagination.page', 1)
                ->where('pagination.per_page', 3)
                ->where('pagination.total', 5)
                ->where('pagination.has_more', true));

        $this->getJson(route('customer.menu.data', ['page' => 2]))
            ->assertOk()
            ->assertJsonCount(2, 'menus')
            ->assertJsonPath('menus.0.name', 'Menu 04')
            ->assertJsonPath('menus.1.name', 'Menu 05')
            ->assertJsonPath('pagination.page', 2)
            ->assertJsonPath('pagination.per_page', 3)
            ->assertJsonPath('pagination.total', 5)
            ->assertJsonPath('pagination.has_more', false);

        $explicit = app(CustomerMenuCatalog::class)->paginateMenus(null, '', 1, 4);
        $this->assertCount(4, $explicit['menus']);
        $this->assertSame(4, $explicit['pagination']['per_page']);
    }

    public function test_non_positive_configured_page_size_is_clamped_to_one(): void
    {
        $category = $this->makeCategory('Kopi');

        for ($i = 1; $i <= 3; $i++) {
            $this->makeMenu($category, sprintf('Menu %02d', $i));
        }

        foreach ([0, -5] as $invalidPerPage) {
            config(['limits.customer_menu_per_page' => $invalidPerPage]);

            $this->getJson(route('customer.menu.data'))
                ->assertOk()
                ->assertJsonCount(1, 'menus')
                ->assertJsonPath('menus.0.name', 'Menu 01')
                ->assertJsonPath('pagination.page', 1)
                ->assertJsonPath('pagination.per_page', 1)
                ->assertJsonPath('pagination.total', 3)
                ->assertJsonPath('pagination.has_more', true);

            $this->getJson(route('customer.menu.data', ['page' => 2]))
                ->assertOk()
                ->assertJsonCount(1, 'menus')
                ->assertJsonPath('menus.0.name', 'Menu 02')
                ->assertJsonPath('pagination.page', 2)
                ->assertJsonPath('pagination.per_page', 1)
                ->assertJsonPath('pagination.total', 3)
                ->assertJsonPath('pagination.has_more', true);
        }
    }

    public function test_category_and_search_filters_run_on_the_server_with_filtered_pagination(): void
    {
        $kopi = $this->makeCategory('Kopi');
        $teh = $this->makeCategory('Teh');
        $this->makeMenu($kopi, 'Kopi Susu');
        $this->makeMenu($kopi, 'Kopi Hitam');
        $this->makeMenu($kopi, 'Kopi Rahasia', 'inactive');
        $this->makeMenu($teh, 'Teh Melati');

        $this->get(route('customer.menu', ['category' => $teh->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 1)
                ->where('menus.0.name', 'Teh Melati')
                ->where('filters.category', $teh->id)
                ->where('filters.search', '')
                ->where('pagination.total', 1)
                ->where('pagination.has_more', false)
                ->where('categories.0.name', 'Kopi')
                ->where('categories.0.menu_count', 2)
                ->where('categories.1.name', 'Teh')
                ->where('categories.1.menu_count', 1));

        $this->get(route('customer.menu', ['search' => 'KOPI']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 2)
                ->where('menus.0.name', 'Kopi Hitam')
                ->where('menus.1.name', 'Kopi Susu')
                ->where('filters.category', null)
                ->where('filters.search', 'KOPI')
                ->where('pagination.total', 2));

        $this->get(route('customer.menu', ['category' => $kopi->id, 'search' => 'hitam']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 1)
                ->where('menus.0.name', 'Kopi Hitam')
                ->where('pagination.total', 1));

        $this->get(route('customer.menu', ['search' => 'tidak-ada']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 0)
                ->where('pagination.total', 0)
                ->where('pagination.has_more', false));
    }

    public function test_search_escapes_like_wildcards(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, '100% Arabika');
        $this->makeMenu($category, 'A_B');
        $this->makeMenu($category, 'AXB');
        $this->makeMenu($category, 'Kopi\\Susu');

        $this->getJson(route('customer.menu.data', ['search' => '%']))
            ->assertOk()
            ->assertJsonCount(1, 'menus')
            ->assertJsonPath('menus.0.name', '100% Arabika');

        $this->getJson(route('customer.menu.data', ['search' => '_']))
            ->assertOk()
            ->assertJsonCount(1, 'menus')
            ->assertJsonPath('menus.0.name', 'A_B');

        $this->getJson(route('customer.menu.data', ['search' => '\\']))
            ->assertOk()
            ->assertJsonCount(1, 'menus')
            ->assertJsonPath('menus.0.name', 'Kopi\\Susu');
    }

    public function test_data_endpoint_returns_only_menus_filters_and_pagination(): void
    {
        $kopi = $this->makeCategory('Kopi');
        $this->makeMenu($kopi, 'Kopi Susu');
        $this->makeMenu($kopi, 'Kopi Hitam');
        $this->makeMenu($kopi, 'Kopi Rahasia', 'inactive');

        $response = $this->getJson(route('customer.menu.data', [
            'category' => $kopi->id,
            'search' => 'kopi',
            'page' => 1,
        ]));

        $response->assertOk()
            ->assertJsonCount(2, 'menus')
            ->assertJsonPath('filters.category', $kopi->id)
            ->assertJsonPath('filters.search', 'kopi')
            ->assertJsonPath('pagination.page', 1)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.has_more', false);

        $keys = array_keys($response->json());
        sort($keys);
        $this->assertSame(['filters', 'menus', 'pagination'], $keys);
    }

    public function test_data_endpoint_keeps_table_binding_consistent_when_meja_is_passed(): void
    {
        $table = CafeTable::create(['table_number' => 12]);
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->getJson(route('customer.menu.data', ['meja' => $table->short_code]))
            ->assertOk()
            ->assertJsonCount(1, 'menus');

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));

        $this->getJson(route('customer.menu.data', ['meja' => 'abc']))
            ->assertNotFound();
    }

    public function test_menu_page_falls_back_to_the_bound_session_table_when_query_is_absent(): void
    {
        $table = CafeTable::create(['table_number' => 21]);
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->has('menus', 1)
                ->where('table.table_number', $table->table_number)
                ->where('table.short_code', $table->short_code));
    }

    public function test_menu_page_query_table_overrides_the_bound_session_table(): void
    {
        $sessionTable = CafeTable::create(['table_number' => 22]);
        $queryTable = CafeTable::create(['table_number' => 23]);
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->withSession([CustomerSession::TABLE_KEY => $sessionTable->id])
            ->get(route('customer.menu', ['meja' => $queryTable->short_code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->where('table.table_number', $queryTable->table_number)
                ->where('table.short_code', $queryTable->short_code));

        $this->assertSame($queryTable->id, session(CustomerSession::TABLE_KEY));
    }

    public function test_menu_page_without_query_or_session_table_keeps_table_null(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->where('table', null));
    }

    public function test_menu_page_rejects_an_invalid_meja_even_when_a_session_table_is_bound(): void
    {
        $table = CafeTable::create(['table_number' => 24]);

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->get(route('customer.menu', ['meja' => 'abc']))
            ->assertNotFound();
    }

    public function test_data_endpoint_keeps_the_bound_session_table_when_meja_is_absent(): void
    {
        $table = CafeTable::create(['table_number' => 25]);
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->getJson(route('customer.menu.data'))
            ->assertOk()
            ->assertJsonCount(1, 'menus');

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
    }

    public function test_data_endpoint_rejects_invalid_filters_with_422(): void
    {
        $this->getJson(route('customer.menu.data', ['category' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category');

        $this->getJson(route('customer.menu.data', ['page' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');

        $this->getJson(route('customer.menu.data', ['search' => str_repeat('a', 101)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');
    }

    public function test_inertia_menu_sanitizes_invalid_query_params_without_redirecting(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $longSearch = str_repeat('a', 150);

        $this->get(route('customer.menu', [
            'category' => 'abc',
            'search' => $longSearch,
            'page' => '-4',
        ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->where('filters.category', null)
                ->where('filters.search', str_repeat('a', 100))
                ->where('pagination.page', 1)
                ->has('menus', 0));

        $this->get(route('customer.menu', ['category' => 'all', 'page' => '1']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.category', null)
                ->where('pagination.page', 1));
    }

    public function test_menu_payloads_never_expose_cost_or_recipe_fields(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu', 'active', [
            'discounted_price' => 10000,
            'image' => 'menus/kopi-susu.webp',
        ]);

        $index = $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('menus', 1)
                ->missing('menus.0.cost_price')
                ->missing('menus.0.menuIngredients'));

        $this->assertSafeMenuShape($index->inertiaProps('menus')[0]);

        $data = $this->getJson(route('customer.menu.data'))->assertOk();
        $this->assertSafeMenuShape($data->json('menus.0'));
        $this->assertSame(10000, $data->json('menus.0.discounted_price'));
        $this->assertSame(StorageUrl::public('menus/kopi-susu.webp'), $data->json('menus.0.image'));
    }

    public function test_menu_images_resolve_relative_storage_paths_and_keep_absolute_paths(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'A Relatif', 'active', ['image' => 'menus/foo.webp']);
        $this->makeMenu($category, 'B Root Relative', 'active', ['image' => '/images/x.webp']);
        $this->makeMenu($category, 'C Absolute', 'active', ['image' => 'https://cdn.example.com/y.webp']);
        $this->makeMenu($category, 'D Protocol Relative', 'active', ['image' => '//cdn.example.com/z.webp']);
        $this->makeMenu($category, 'E Data Uri', 'active', ['image' => 'data:image/png;base64,AAAA']);
        $this->makeMenu($category, 'F Tanpa Gambar');

        $response = $this->getJson(route('customer.menu.data'))->assertOk();
        $images = collect($response->json('menus'))->pluck('image', 'name')->all();

        $this->assertSame(StorageUrl::public('menus/foo.webp'), $images['A Relatif']);
        $this->assertSame('/images/x.webp', $images['B Root Relative']);
        $this->assertSame('https://cdn.example.com/y.webp', $images['C Absolute']);
        $this->assertSame('//cdn.example.com/z.webp', $images['D Protocol Relative']);
        $this->assertSame('data:image/png;base64,AAAA', $images['E Data Uri']);
        $this->assertNull($images['F Tanpa Gambar']);

        $index = $this->get(route('customer.menu'))->assertOk();
        $indexImages = collect($index->inertiaProps('menus'))->pluck('image', 'name')->all();

        $this->assertSame(StorageUrl::public('menus/foo.webp'), $indexImages['A Relatif']);
        $this->assertSame('/images/x.webp', $indexImages['B Root Relative']);
        $this->assertNull($indexImages['F Tanpa Gambar']);
    }

    public function test_category_metadata_cache_is_cleared_when_a_menu_changes(): void
    {
        $category = $this->makeCategory('Kopi');
        $this->makeMenu($category, 'Kopi Susu');

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('categories.0.menu_count', 1));

        $cached = Cache::get(CustomerMenuCatalog::CACHE_KEY);
        $this->assertIsArray($cached);
        $this->assertArrayNotHasKey('menus', $cached[0]);

        $this->makeMenu($category, 'Kopi Hitam');

        $this->assertFalse(Cache::has(CustomerMenuCatalog::CACHE_KEY));

        $this->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.menu_count', 2)
                ->has('menus', 2));
    }

    /**
     * @return array{0: int, 1: TestResponse}
     */
    private function measureMenuDataRequest(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson(route('customer.menu.data'));

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$queryCount, $response];
    }

    public function test_menu_data_query_count_stays_bounded_as_catalog_grows(): void
    {
        $category = $this->makeCategory('Kopi');

        for ($i = 1; $i <= 40; $i++) {
            $this->makeMenu($category, sprintf('Menu %03d', $i));
        }

        [$firstCount, $firstResponse] = $this->measureMenuDataRequest();
        $firstResponse->assertOk()
            ->assertJsonCount(40, 'menus')
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.total', 40);

        for ($i = 41; $i <= 80; $i++) {
            $this->makeMenu($category, sprintf('Menu %03d', $i));
        }

        [$secondCount, $secondResponse] = $this->measureMenuDataRequest();
        $secondResponse->assertOk()
            ->assertJsonCount(50, 'menus')
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.total', 80);

        $this->assertSame($firstCount, $secondCount);
        $this->assertLessThanOrEqual(10, $secondCount);
    }
}
