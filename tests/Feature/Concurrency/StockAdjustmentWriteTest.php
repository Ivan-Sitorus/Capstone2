<?php

namespace Tests\Feature\Concurrency;

use App\Enums\AdjustmentType;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Services\StockReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The adjustment service no longer saves a stale batch model. Increases are
 * conditional updates plus an in-transaction re-read; decreases go through the
 * guarded InventoryService batch deduction.
 */
class StockAdjustmentWriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_increase_and_decrease_use_guarded_batch_updates(): void
    {
        $ingredient = Ingredient::factory()->create([
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        $batch = IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 5,
            'expiry_date' => null,
            'received_at' => now(),
            'payment_status' => 'unpaid',
        ]);

        $service = app(StockReconciliationService::class);

        $increase = $service->createManualAdjustment(
            ingredientId: $ingredient->id,
            quantity: 2.5,
            adjustmentType: AdjustmentType::Increase->value,
            reason: 'test increase',
        );

        $this->assertSame(7.5, (float) $batch->fresh()->quantity);
        $this->assertSame(7.5, (float) $increase->quantity_after);
        $this->assertDatabaseHas('stock_movements', [
            'stock_adjustment_id' => $increase->id,
            'movement_type' => 'adjustment_increase',
            'quantity_before' => 5,
            'quantity_change' => 2.5,
            'quantity_after' => 7.5,
        ]);

        $decrease = $service->createManualAdjustment(
            ingredientId: $ingredient->id,
            quantity: 1.5,
            adjustmentType: AdjustmentType::Decrease->value,
            reason: 'test decrease',
        );

        $this->assertSame(6.0, (float) $batch->fresh()->quantity);
        $this->assertSame(6.0, (float) $decrease->quantity_after);
        $this->assertDatabaseHas('stock_movements', [
            'stock_adjustment_id' => $decrease->id,
            'movement_type' => 'adjustment_decrease',
            'quantity_after' => 6,
        ]);
    }
}
