<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Models\Category;
use App\Models\Menu;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin menu pagination must be real: only 30/40/50 may reach the table query,
 * and a stale or hostile `per_page` value must fall back to the default.
 */
class MenuTablePaginationTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    private function makeMenus(int $count): void
    {
        $category = Category::create(['name' => 'Kopi']);

        for ($i = 1; $i <= $count; $i++) {
            Menu::create([
                'category_id' => $category->id,
                'name' => 'Menu '.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'price' => 12000,
                'cost_price' => 7000,
                'status' => 'active',
            ]);
        }
    }

    public function test_admin_menu_table_accepts_allowlisted_page_size_from_query(): void
    {
        $this->actingAsAdmin();
        $this->makeMenus(45);

        $component = Livewire::withQueryParams(['per_page' => 40])->test(ListMenus::class);

        $component->assertOk();

        $this->assertSame(40, $component->instance()->getTableRecordsPerPage());
        $this->assertCount(40, $component->instance()->getTableRecords());
    }

    public function test_admin_menu_table_falls_back_for_invalid_page_size(): void
    {
        $this->actingAsAdmin();
        $this->makeMenus(45);

        $component = Livewire::withQueryParams(['per_page' => 999])->test(ListMenus::class);

        $component->assertOk();

        $this->assertSame(30, $component->instance()->getTableRecordsPerPage());
        $this->assertCount(30, $component->instance()->getTableRecords());
    }

    public function test_admin_menu_table_offers_only_allowlisted_page_sizes(): void
    {
        $this->actingAsAdmin();

        $table = Livewire::test(ListMenus::class)->instance()->getTable();

        $this->assertSame([30, 40, 50], $table->getPaginationPageOptions());
        $this->assertSame(30, $table->getDefaultPaginationPageOption());
        $this->assertTrue($table->enforcesPaginationPageOptions());
    }
}
