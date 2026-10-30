<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\StockResource\Pages\ManageBatches;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class IngredientBatchCrudTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): void
    {
        $admin = User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    private function makeBatch(Ingredient $ingredient, float $quantity): IngredientBatch
    {
        return IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'initial_quantity' => $quantity,
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subDay(),
            'payment_status' => 'paid',
            'total_cost' => 2000,
        ]);
    }

    public function test_depleted_batches_remain_listed_without_a_depleted_toggle(): void
    {
        $this->asAdmin();

        $ingredient = Ingredient::create([
            'name' => 'Kopi Batch Habis',
            'unit' => 'gram', 'batch_mode' => 'fefo',
            'low_stock_threshold' => 50,
        ]);

        $remaining = $this->makeBatch($ingredient, 40);
        $depleted = $this->makeBatch($ingredient, 0);

        Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->assertOk()
            ->assertCanSeeTableRecords([$remaining, $depleted])
            ->assertActionHasLabel(TestAction::make('create')->table(), 'Buat batch bahan baku')
            ->assertActionDoesNotExist(TestAction::make('toggle_depleted')->table());
    }

    public function test_batch_can_be_created_and_updated_for_ingredient(): void
    {
        $ingredient = Ingredient::create([
            'name' => 'Kopi Batch Test',
            'unit' => 'gram', 'batch_mode' => 'fefo',
            'low_stock_threshold' => 50,
        ]);

        $batch = IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 100,
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subDay(), 'payment_status' => 'paid',
            'total_cost' => 2000,
        ]);

        $this->assertDatabaseHas('ingredient_batches', [
            'id' => $batch->id,
            'ingredient_id' => $ingredient->id,
        ]);

        $batch->update([
            'quantity' => 75,
        ]);

        $this->assertDatabaseHas('ingredient_batches', [
            'id' => $batch->id,
            'quantity' => 75,
        ]);
    }

    public function test_batches_are_sorted_by_expiry_then_received_for_fefo_fifo_reference(): void
    {
        $ingredient = Ingredient::create([
            'name' => 'Gula Batch Test',
            'unit' => 'gram', 'batch_mode' => 'fefo',
            'low_stock_threshold' => 20,
        ]);

        IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 40,
            'expiry_date' => now()->addDays(30)->toDateString(),
            'received_at' => now()->subDays(2), 'payment_status' => 'paid',
            'total_cost' => 1000,
        ]);

        IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 60,
            'expiry_date' => now()->addDays(7)->toDateString(),
            'received_at' => now()->subDays(1), 'payment_status' => 'paid',
            'total_cost' => 1000,
        ]);

        $first = $ingredient->batches()
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->first();

        $this->assertSame(60.0, (float) $first->quantity);
    }
}
