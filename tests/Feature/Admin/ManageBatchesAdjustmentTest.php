<?php

namespace Tests\Feature\Admin;

use App\Enums\AdjustmentType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\StockResource\Pages\ManageBatches;
use App\Models\BatchPayment;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\StockAdjustment;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Batch quantity changes in the Filament stock page must allocate the
 * adjustment code and insert the row atomically through
 * StockReconciliationService::createAdjustment().
 */
class ManageBatchesAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);

        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    private function makeIngredient(): Ingredient
    {
        return Ingredient::create([
            'name' => 'Kopi Batch Adjustment',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ]);
    }

    private function makeBatch(Ingredient $ingredient, float $quantity): IngredientBatch
    {
        return IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'initial_quantity' => $quantity,
            'total_cost' => 50000,
            'payment_status' => 'unpaid',
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subDay(),
        ]);
    }

    public function test_edit_quantity_uses_atomic_create_adjustment(): void
    {
        $admin = $this->asAdmin();
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10);

        Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->callAction(TestAction::make(EditAction::class)->table($batch), [
                'quantity' => 12.5,
                'total_harga' => 50000,
            ]);

        $adjustment = StockAdjustment::query()->where('ingredient_id', $ingredient->id)->sole();

        $this->assertMatchesRegularExpression('/^ADJ-\d{6}-\d+$/', $adjustment->code);
        $this->assertSame(AdjustmentType::Increase, $adjustment->adjustment_type);
        $this->assertSame(2.5, (float) $adjustment->quantity);
        $this->assertSame(10.0, (float) $adjustment->quantity_before);
        $this->assertSame(12.5, (float) $adjustment->quantity_after);
        $this->assertSame($admin->id, $adjustment->reported_by);
        $this->assertSame(12.5, (float) $batch->fresh()->quantity);
    }

    public function test_delete_batch_remaining_stock_uses_atomic_create_adjustment(): void
    {
        $admin = $this->asAdmin();
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25);

        Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->callAction(TestAction::make(DeleteAction::class)->table($batch));

        $this->assertSoftDeleted('ingredient_batches', ['id' => $batch->id]);

        $adjustment = StockAdjustment::query()->where('ingredient_id', $ingredient->id)->sole();

        $this->assertMatchesRegularExpression('/^ADJ-\d{6}-\d+$/', $adjustment->code);
        $this->assertSame(AdjustmentType::Decrease, $adjustment->adjustment_type);
        $this->assertSame(25.0, (float) $adjustment->quantity);
        $this->assertSame(25.0, (float) $adjustment->quantity_before);
        $this->assertSame(0.0, (float) $adjustment->quantity_after);
        $this->assertSame($admin->id, $adjustment->reported_by);
    }

    public function test_create_batch_records_purchase_movement_and_initial_payment(): void
    {
        $this->asAdmin();
        $ingredient = $this->makeIngredient();

        Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->callAction(TestAction::make('create')->table(), [
                'quantity' => 10,
                'expiry_date' => now()->addDays(10)->toDateString(),
                'received_at' => now()->subHour()->format('Y-m-d H:i:s'),
                'supplier_name' => 'CV Sumber Kopi',
                'total_harga' => 50000,
                'total_dibayar' => 20000,
                'allow_expired_usage' => false,
            ]);

        $batch = IngredientBatch::query()->where('ingredient_id', $ingredient->id)->sole();

        $this->assertSame(10.0, (float) $batch->quantity);
        $this->assertSame(10.0, (float) $batch->initial_quantity);
        $this->assertSame(50000, (int) $batch->total_cost);
        $this->assertSame(PaymentStatus::Unpaid, $batch->payment_status);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_batch_id' => $batch->id,
            'movement_type' => 'purchase',
            'source_type' => 'batch_addition',
            'quantity_before' => 0,
            'quantity_change' => 10,
            'quantity_after' => 10,
            'reference' => $batch->batch_code,
        ]);

        $this->assertDatabaseHas('batch_payments', [
            'ingredient_batch_id' => $batch->id,
            'amount' => 20000,
            'payment_method' => 'cash',
        ]);
    }

    public function test_edit_quantity_cannot_drop_total_below_paid_amount(): void
    {
        $this->asAdmin();
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10);

        BatchPayment::create([
            'ingredient_batch_id' => $batch->id,
            'amount' => 30000,
            'payment_date' => now(),
            'payment_method' => 'cash',
        ]);

        Livewire::test(ManageBatches::class, ['record' => $ingredient])
            ->callAction(TestAction::make(EditAction::class)->table($batch), [
                'quantity' => 12,
                'total_harga' => 10000,
            ])
            ->assertNotified('Total harga tidak boleh kurang dari total dibayar');

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame(10.0, (float) $batch->fresh()->quantity);
        $this->assertSame(50000, (int) $batch->fresh()->total_cost);
    }

    public function test_manage_batches_delegates_writes_to_the_batch_lifecycle_service(): void
    {
        $source = file_get_contents(app_path('Filament/Resources/StockResource/Pages/ManageBatches.php'));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('StockAdjustment::create(', $source);
        $this->assertStringNotContainsString('StockMovement::create(', $source);
        $this->assertStringNotContainsString('batches()->create(', $source);
        $this->assertStringNotContainsString('batchPayments()->create(', $source);
        $this->assertStringNotContainsString('generateAdjustmentCode()', $source);
        $this->assertSame(0, substr_count($source, 'StockReconciliationService::createAdjustment('));
        $this->assertStringContainsString('BatchLifecycleService', $source);
    }
}
