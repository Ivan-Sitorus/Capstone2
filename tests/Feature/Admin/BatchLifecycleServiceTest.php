<?php

namespace Tests\Feature\Admin;

use App\Enums\AdjustmentType;
use App\Enums\PaymentStatus;
use App\Models\BatchPayment;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\BatchLifecycleService;
use App\Services\Stock\Exceptions\BatchConcurrentModificationException;
use App\Services\Stock\Exceptions\BatchDeleteBlockedException;
use App\Services\Stock\Exceptions\BatchUpdateBlockedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * The batch lifecycle writes must stay atomic: a failure after any partial
 * write leaves no orphan batch, movement, adjustment, or supplier payment.
 */
class BatchLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): BatchLifecycleService
    {
        return app(BatchLifecycleService::class);
    }

    private function makeIngredient(array $overrides = []): Ingredient
    {
        return Ingredient::create(array_merge([
            'name' => 'Kopi '.uniqid(),
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'low_stock_threshold' => 1,
        ], $overrides));
    }

    private function makeBatch(
        Ingredient $ingredient,
        float $quantity = 10,
        int $totalCost = 50000,
        int $paid = 0,
    ): IngredientBatch {
        $batch = IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'initial_quantity' => $quantity,
            'total_cost' => $totalCost,
            'payment_status' => 'unpaid',
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subDay(),
        ]);

        if ($paid > 0) {
            BatchPayment::create([
                'ingredient_batch_id' => $batch->id,
                'amount' => $paid,
                'payment_date' => now(),
                'payment_method' => 'cash',
            ]);
        }

        return $batch->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(array $overrides = []): array
    {
        return array_merge([
            'quantity' => 10,
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subHour(),
            'supplier_name' => 'CV Sumber Kopi',
            'total_harga' => 50000,
            'total_dibayar' => 0,
            'allow_expired_usage' => false,
        ], $overrides);
    }

    public function test_create_batch_writes_batch_movement_and_initial_payment(): void
    {
        $ingredient = $this->makeIngredient();

        $batch = $this->service()->createBatch($ingredient, $this->createPayload([
            'total_dibayar' => 20000,
        ]));

        $this->assertSame(10.0, (float) $batch->quantity);
        $this->assertSame(10.0, (float) $batch->initial_quantity);
        $this->assertSame(50000, (int) $batch->total_cost);
        $this->assertSame(PaymentStatus::Unpaid, $batch->payment_status);

        $movement = StockMovement::query()->sole();

        $this->assertSame($batch->id, $movement->ingredient_batch_id);
        $this->assertSame('purchase', $movement->movement_type->value);
        $this->assertSame('batch_addition', $movement->source_type->value);
        $this->assertSame(0.0, (float) $movement->quantity_before);
        $this->assertSame(10.0, (float) $movement->quantity_change);
        $this->assertSame(10.0, (float) $movement->quantity_after);
        $this->assertSame($batch->batch_code, $movement->reference);

        $payment = BatchPayment::query()->sole();

        $this->assertSame($batch->id, $payment->ingredient_batch_id);
        $this->assertSame(20000, (int) $payment->amount);
    }

    public function test_create_batch_rolls_back_when_movement_write_fails(): void
    {
        $ingredient = $this->makeIngredient();

        StockMovement::creating(function (): void {
            throw new RuntimeException('movement gagal');
        });

        try {
            $this->service()->createBatch($ingredient, $this->createPayload());
            $this->fail('Expected the movement failure to abort the create unit.');
        } catch (RuntimeException $e) {
            $this->assertSame('movement gagal', $e->getMessage());
        }

        $this->assertDatabaseCount('ingredient_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('batch_payments', 0);
    }

    public function test_create_batch_rolls_back_batch_and_movement_when_payment_write_fails(): void
    {
        $ingredient = $this->makeIngredient();

        BatchPayment::creating(function (): void {
            throw new RuntimeException('pembayaran gagal');
        });

        try {
            $this->service()->createBatch($ingredient, $this->createPayload([
                'total_dibayar' => 20000,
            ]));
            $this->fail('Expected the payment failure to abort the create unit.');
        } catch (RuntimeException $e) {
            $this->assertSame('pembayaran gagal', $e->getMessage());
        }

        $this->assertDatabaseCount('ingredient_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('batch_payments', 0);
    }

    public function test_create_batch_rejects_negative_quantity_without_writing(): void
    {
        $ingredient = $this->makeIngredient();

        $this->expectException(InvalidArgumentException::class);

        try {
            $this->service()->createBatch($ingredient, $this->createPayload([
                'quantity' => -1,
            ]));
        } finally {
            $this->assertDatabaseCount('ingredient_batches', 0);
            $this->assertDatabaseCount('stock_movements', 0);
        }
    }

    public function test_update_batch_creates_adjustment_and_recalculates_payment_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10, 50000, 50000);

        $this->assertSame(PaymentStatus::Paid, $batch->payment_status);

        $result = $this->service()->updateBatch($batch, [
            'quantity' => 12.5,
            'total_harga' => 60000,
        ], $admin->id);

        $this->assertNotNull($result->adjustment);
        $this->assertSame('Batch '.$batch->batch_code.': qty 10 → 12.5 gram', $result->quantityNote);

        $adjustment = StockAdjustment::query()->sole();

        $this->assertSame($result->adjustment->id, $adjustment->id);
        $this->assertSame(AdjustmentType::Increase, $adjustment->adjustment_type);
        $this->assertSame(2.5, (float) $adjustment->quantity);
        $this->assertSame(10.0, (float) $adjustment->quantity_before);
        $this->assertSame(12.5, (float) $adjustment->quantity_after);
        $this->assertSame($admin->id, $adjustment->reported_by);

        $batch->refresh();

        $this->assertSame(12.5, (float) $batch->quantity);
        $this->assertSame(60000, (int) $batch->total_cost);
        $this->assertSame(PaymentStatus::Unpaid, $batch->payment_status);
    }

    public function test_update_batch_with_the_same_quantity_is_idempotent(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10);

        $result = $this->service()->updateBatch($batch, [
            'quantity' => 10,
            'total_harga' => 50000,
        ]);

        $this->assertNull($result->adjustment);
        $this->assertNull($result->quantityNote);
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame(10.0, (float) $batch->fresh()->quantity);
    }

    public function test_update_batch_rolls_back_adjustment_when_batch_save_fails(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10);

        IngredientBatch::updating(function (): void {
            throw new RuntimeException('update gagal');
        });

        try {
            $this->service()->updateBatch($batch, [
                'quantity' => 12,
                'total_harga' => 50000,
            ]);
            $this->fail('Expected the batch update failure to abort the edit unit.');
        } catch (RuntimeException $e) {
            $this->assertSame('update gagal', $e->getMessage());
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame(10.0, (float) $batch->fresh()->quantity);
        $this->assertSame(50000, (int) $batch->fresh()->total_cost);
    }

    public function test_update_batch_is_blocked_when_total_cost_is_below_paid_amount(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10, 50000, 30000);

        try {
            $this->service()->updateBatch($batch, [
                'quantity' => 12,
                'total_harga' => 20000,
            ]);
            $this->fail('Expected the paid amount guard to block the edit.');
        } catch (BatchUpdateBlockedException $e) {
            $this->assertSame(30000.0, $e->totalPaid);
            $this->assertSame(20000.0, $e->totalCost);
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame(10.0, (float) $batch->fresh()->quantity);
        $this->assertSame(50000, (int) $batch->fresh()->total_cost);
    }

    public function test_update_batch_rejects_a_stale_quantity_without_writing(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10);
        $stale = IngredientBatch::query()->findOrFail($batch->id);

        $batch->update(['quantity' => 11]);

        try {
            $this->service()->updateBatch($stale, [
                'quantity' => 12,
                'total_harga' => 50000,
            ]);
            $this->fail('Expected the stale quantity to be rejected.');
        } catch (BatchConcurrentModificationException) {
            // expected
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame(11.0, (float) $batch->fresh()->quantity);
    }

    public function test_delete_batch_is_idempotent_for_an_already_deleted_batch(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25);

        $this->assertTrue($this->service()->deleteBatch($batch));
        $this->assertTrue($this->service()->deleteBatch($batch));

        $this->assertSoftDeleted('ingredient_batches', ['id' => $batch->id]);
        $this->assertDatabaseCount('stock_adjustments', 1);
    }

    public function test_delete_batch_writes_zero_stock_adjustment_and_soft_deletes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25);

        $this->assertTrue($this->service()->deleteBatch($batch, $admin->id));

        $this->assertSoftDeleted('ingredient_batches', ['id' => $batch->id]);

        $adjustment = StockAdjustment::query()->sole();

        $this->assertSame(AdjustmentType::Decrease, $adjustment->adjustment_type);
        $this->assertSame(25.0, (float) $adjustment->quantity);
        $this->assertSame(25.0, (float) $adjustment->quantity_before);
        $this->assertSame(0.0, (float) $adjustment->quantity_after);
        $this->assertSame($admin->id, $adjustment->reported_by);
    }

    public function test_delete_batch_rolls_back_adjustment_when_delete_fails(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25);

        IngredientBatch::deleting(function (): void {
            throw new RuntimeException('delete gagal');
        });

        try {
            $this->service()->deleteBatch($batch);
            $this->fail('Expected the delete failure to abort the delete unit.');
        } catch (RuntimeException $e) {
            $this->assertSame('delete gagal', $e->getMessage());
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseHas('ingredient_batches', [
            'id' => $batch->id,
            'deleted_at' => null,
        ]);
        $this->assertSame(25.0, (float) $batch->fresh()->quantity);
    }

    public function test_delete_batch_is_blocked_by_stock_movement_history(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25);

        StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'ingredient_batch_id' => $batch->id,
            'movement_type' => 'sale',
            'quantity_before' => 25,
            'quantity_change' => -5,
            'quantity_after' => 20,
        ]);

        try {
            $this->service()->deleteBatch($batch);
            $this->fail('Expected movement history to block the delete.');
        } catch (BatchDeleteBlockedException $e) {
            $this->assertSame(['riwayat pemakaian stok'], $e->blockers);
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseHas('ingredient_batches', [
            'id' => $batch->id,
            'deleted_at' => null,
        ]);
    }

    public function test_delete_batch_is_blocked_by_supplier_payment_history(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 25, 50000, 10000);

        try {
            $this->service()->deleteBatch($batch);
            $this->fail('Expected payment history to block the delete.');
        } catch (BatchDeleteBlockedException $e) {
            $this->assertSame(['riwayat pembayaran supplier'], $e->blockers);
        }

        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseHas('ingredient_batches', [
            'id' => $batch->id,
            'deleted_at' => null,
        ]);
    }

    public function test_record_supplier_payment_rejects_overpayment_without_writing(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10, 50000, 20000);

        try {
            $this->service()->recordSupplierPayment($batch, [
                'amount' => 40000,
                'payment_date' => now(),
                'payment_method' => 'cash',
            ]);
            $this->fail('Expected the remaining-debt guard to reject the payment.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Jumlah pembayaran melebihi sisa utang.', $e->getMessage());
        }

        $this->assertDatabaseCount('batch_payments', 1);
        $this->assertSame(PaymentStatus::Unpaid, $batch->fresh()->payment_status);
    }

    public function test_record_supplier_payment_marks_batch_paid(): void
    {
        $ingredient = $this->makeIngredient();
        $batch = $this->makeBatch($ingredient, 10, 50000, 20000);

        $payment = $this->service()->recordSupplierPayment($batch, [
            'amount' => 30000,
            'payment_date' => now(),
            'payment_method' => 'transfer',
        ]);

        $this->assertSame(30000, (int) $payment->amount);
        $this->assertSame(PaymentStatus::Paid, $batch->fresh()->payment_status);
    }
}
