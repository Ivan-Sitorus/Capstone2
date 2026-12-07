<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\StockResource;
use App\Filament\Resources\StockResource\Pages\ManageBatches;
use App\Models\Ingredient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StockBatchRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    public function test_batch_page_uses_singular_slug_and_colon_title(): void
    {
        // Given an ingredient.
        $ingredient = Ingredient::create([
            'name' => 'Kopi Route',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);

        // When the batch page URL is generated.
        $url = StockResource::getUrl('batch', ['record' => $ingredient]);
        $path = parse_url($url, PHP_URL_PATH);

        // Then it uses the singular /batch slug and renders with a colon title.
        $this->assertSame('/admin/bahan-baku/'.$ingredient->public_id.'/batch', $path);

        $this->get($path)->assertSuccessful()->assertSee('Batch Stok: '.$ingredient->name);

        $page = Livewire::test(ManageBatches::class, ['record' => $ingredient]);

        $this->assertSame('Batch Stok: '.$ingredient->name, $page->instance()->getTitle());
        $this->assertContains(
            'Batch Stok: '.$ingredient->name,
            array_map('strval', $page->instance()->getBreadcrumbs()),
        );
    }

    public function test_old_plural_batches_url_is_gone(): void
    {
        // Given an ingredient.
        $ingredient = Ingredient::create([
            'name' => 'Kopi Route Lama',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);

        // When the legacy plural URL is requested.
        // Then there is no redirect and the page is not found.
        $this->get('/admin/bahan-baku/'.$ingredient->public_id.'/batches')->assertNotFound();
    }
}
