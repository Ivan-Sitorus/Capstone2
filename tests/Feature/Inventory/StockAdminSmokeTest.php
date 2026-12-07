<?php

namespace Tests\Feature\Inventory;

use App\Filament\Resources\StockResource;
use App\Models\Ingredient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockAdminSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_adjustment_and_history_pages_render(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = Ingredient::factory()->create(['batch_mode' => 'fefo']);

        $this->actingAs($admin, 'admin');

        $this->get('/admin/penyesuaian-stok')->assertSuccessful();
        $this->get('/admin/bahan-baku')->assertSuccessful();
    }

    public function test_stock_history_page_renders_from_the_public_id_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Sejarah',
            'batch_mode' => 'fefo',
        ]);

        $url = StockResource::getUrl('history', ['record' => $ingredient]);

        $this->assertStringContainsString('/admin/bahan-baku/'.$ingredient->public_id.'/history', $url);

        $this->actingAs($admin, 'admin')
            ->get($url)
            ->assertSuccessful()
            ->assertSee('Riwayat Stok: '.$ingredient->name);
    }

    public function test_stock_history_page_rejects_the_numeric_id_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = Ingredient::factory()->create(['batch_mode' => 'fefo']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/bahan-baku/'.$ingredient->id.'/history')
            ->assertNotFound();
    }
}
