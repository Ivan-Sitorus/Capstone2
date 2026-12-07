<?php

namespace App\Services\Stock;

use App\Enums\AdjustmentType;
use App\Enums\BatchMode;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SourceType;
use App\Models\BatchPayment;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\StockMovement;
use App\Services\Stock\Exceptions\BatchConcurrentModificationException;
use App\Services\Stock\Exceptions\BatchDeleteBlockedException;
use App\Services\Stock\Exceptions\BatchUpdateBlockedException;
use App\Services\StockReconciliationService;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Single write API for the ingredient batch lifecycle.
 *
 * Transaction: one immediate transaction per use case. createBatch() owns the
 * transaction for batch + purchase movement + optional initial supplier
 * payment; recordSupplierPayment() joins that transaction instead of opening a
 * second wrapper. updateBatch() and deleteBatch() own their adjustment +
 * batch write unit. Adjustment code allocation stays inside
 * StockReconciliationService::createAdjustment(), which uses a savepoint within
 * the caller's transaction.
 *
 * Side effects: ingredient_batches, stock_movements, batch_payments,
 * stock_adjustments.
 * Caller: ManageBatches Filament page.
 */
final class BatchLifecycleService
{
    private const QUANTITY_EPSILON = 0.001;

    private const MONEY_EPSILON = 0.000001;

    /**
     * Create a batch, its purchase movement, and the optional initial supplier
     * payment as one atomic unit.
     *
     * @param  array<string, mixed>  $data  Normalized Filament form state.
     */
    public function createBatch(Ingredient $ingredient, array $data): IngredientBatch
    {
        return SqliteRetry::run(fn (): IngredientBatch => DB::transaction(function () use ($ingredient, $data): IngredientBatch {
            $quantity = $this->quantity($data['quantity'] ?? null);
            $totalCost = $this->money($data['total_harga'] ?? $data['total_cost'] ?? 0, 'Total harga');
            $totalPaid = $this->money($data['total_dibayar'] ?? 0, 'Total dibayar');
            $expiryDate = $data['expiry_date'] ?? null;

            $this->assertNonNegative($quantity, 'Jumlah batch');
            $this->assertNonNegative($totalCost, 'Total harga');
            $this->assertNonNegative($totalPaid, 'Total dibayar');

            if ($totalPaid > $totalCost + self::MONEY_EPSILON) {
                throw new InvalidArgumentException('Total dibayar tidak boleh melebihi total harga.');
            }

            if ($ingredient->batch_mode === BatchMode::Fefo && blank($expiryDate)) {
                throw new InvalidArgumentException('Tanggal kedaluwarsa wajib diisi untuk mode FEFO.');
            }

            $batch = IngredientBatch::create([
                'ingredient_id' => $ingredient->id,
                'quantity' => $quantity,
                'initial_quantity' => $quantity,
                'expiry_date' => $expiryDate,
                'received_at' => $data['received_at'] ?? now(),
                'supplier_name' => $data['supplier_name'] ?? null,
                'total_cost' => $totalCost,
                'allow_expired_usage' => (bool) ($data['allow_expired_usage'] ?? false),
                // The column is NOT NULL; the payment observer recalculates it
                // as paid when the optional initial payment covers the total.
                'payment_status' => PaymentStatus::Unpaid->value,
            ]);

            StockMovement::create([
                'ingredient_id' => $batch->ingredient_id,
                'ingredient_batch_id' => $batch->id,
                'movement_type' => MovementType::Purchase->value,
                'source_type' => SourceType::BatchAddition->value,
                'quantity_before' => 0,
                'quantity_change' => $batch->quantity,
                'quantity_after' => $batch->quantity,
                'reference' => $batch->batch_code,
            ]);

            if ($totalPaid > 0) {
                // Joins the transaction above; the public method only wraps a
                // standalone payment in its own unit.
                $this->recordSupplierPayment($batch, [
                    'amount' => $totalPaid,
                    'payment_date' => now(),
                    'payment_method' => PaymentMethod::Cash->value,
                ]);
            }

            return $batch->refresh();
        }, 1));
    }

    /**
     * Update the editable batch fields. A quantity change writes one
     * StockAdjustment in the same unit as the batch update and payment-status
     * recalculation.
     *
     * @param  array<string, mixed>  $data  Normalized Filament form state.
     *
     * @throws BatchUpdateBlockedException
     * @throws BatchConcurrentModificationException
     */
    public function updateBatch(IngredientBatch $batch, array $data, ?int $actorId = null): BatchUpdateResult
    {
        return SqliteRetry::run(fn (): BatchUpdateResult => DB::transaction(function () use ($batch, $data, $actorId): BatchUpdateResult {
            $fresh = IngredientBatch::query()->find($batch->getKey());

            if ($fresh === null) {
                throw new RuntimeException('Batch tidak ditemukan.');
            }

            $this->assertQuantityUnchanged($batch, $fresh);

            $totalCost = $this->money(
                $data['total_harga'] ?? $data['total_cost'] ?? $fresh->total_cost ?? 0,
                'Total harga',
            );
            $this->assertNonNegative($totalCost, 'Total harga');

            $totalPaid = (float) $fresh->batchPayments()->sum('amount');

            if ($totalPaid > $totalCost + self::MONEY_EPSILON) {
                throw new BatchUpdateBlockedException($totalPaid, $totalCost);
            }

            $oldQuantity = (float) $fresh->quantity;
            $hasQuantity = array_key_exists('quantity', $data);
            $newQuantity = $hasQuantity ? $this->quantity($data['quantity']) : $oldQuantity;
            $this->assertNonNegative($newQuantity, 'Jumlah batch');

            $quantityChanged = $hasQuantity
                && abs($newQuantity - $oldQuantity) >= self::QUANTITY_EPSILON;

            $adjustment = null;
            $note = null;

            if ($quantityChanged) {
                $unit = $fresh->ingredient?->unit?->value ?? '';
                $batchCode = $fresh->batch_code ?? '#'.$fresh->id;
                $note = "Batch {$batchCode}: qty {$oldQuantity} → {$newQuantity} {$unit}";

                $adjustment = StockReconciliationService::createAdjustment([
                    'ingredient_id' => $fresh->ingredient_id,
                    'adjustment_type' => $newQuantity > $oldQuantity
                        ? AdjustmentType::Increase->value
                        : AdjustmentType::Decrease->value,
                    'quantity' => abs($newQuantity - $oldQuantity),
                    'quantity_before' => $oldQuantity,
                    'quantity_after' => $newQuantity,
                    'reason' => $note,
                    'reported_by' => $actorId,
                    'adjusted_at' => now(),
                ]);
            }

            $attributes = ['total_cost' => $totalCost];

            foreach (['quantity', 'expiry_date', 'received_at', 'supplier_name', 'allow_expired_usage'] as $key) {
                if (array_key_exists($key, $data)) {
                    $attributes[$key] = $data[$key];
                }
            }

            if ($hasQuantity) {
                $attributes['quantity'] = $newQuantity;
            }

            $fresh->fill($attributes)->save();
            $fresh->refresh();
            $fresh->recalculatePaymentStatus();

            return new BatchUpdateResult($fresh, $adjustment, $note);
        }, 1));
    }

    /**
     * Delete a batch that has no stock or payment history. Remaining stock is
     * written as one decrease adjustment in the same transaction as the soft
     * delete. A already-soft-deleted batch is treated as an idempotent success.
     *
     * @throws BatchDeleteBlockedException
     * @throws BatchConcurrentModificationException
     */
    public function deleteBatch(IngredientBatch $batch, ?int $actorId = null): bool
    {
        return SqliteRetry::run(fn (): bool => DB::transaction(function () use ($batch, $actorId): bool {
            $fresh = IngredientBatch::query()->find($batch->getKey());

            if ($fresh === null) {
                return true;
            }

            $this->assertQuantityUnchanged($batch, $fresh);

            $hasMovements = $fresh->stockMovements()->exists();
            $hasPayments = $fresh->batchPayments()->exists();

            if ($hasMovements || $hasPayments) {
                $blockers = [];

                if ($hasMovements) {
                    $blockers[] = 'riwayat pemakaian stok';
                }

                if ($hasPayments) {
                    $blockers[] = 'riwayat pembayaran supplier';
                }

                throw new BatchDeleteBlockedException($blockers);
            }

            $quantity = (float) $fresh->quantity;

            if ($quantity > 0) {
                $unit = $fresh->ingredient?->unit?->value ?? '';
                $batchCode = $fresh->batch_code ?? '#'.$fresh->id;
                $note = "Hapus batch {$batchCode}: sisa {$fresh->quantity} {$unit}";

                StockReconciliationService::createAdjustment([
                    'ingredient_id' => $fresh->ingredient_id,
                    'adjustment_type' => AdjustmentType::Decrease->value,
                    'quantity' => $quantity,
                    'quantity_before' => $quantity,
                    'quantity_after' => 0,
                    'reason' => $note,
                    'reported_by' => $actorId,
                    'adjusted_at' => now(),
                ]);
            }

            if (! $fresh->delete()) {
                throw new RuntimeException('Batch gagal dihapus.');
            }

            return true;
        }, 1));
    }

    /**
     * Record one supplier payment against the remaining debt. The row is
     * re-read inside the write unit so concurrent payments cannot exceed the
     * batch total. Observer recalculates payment_status on create.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException
     */
    public function recordSupplierPayment(IngredientBatch $batch, array $data): BatchPayment
    {
        $unit = function () use ($batch, $data): BatchPayment {
            $fresh = IngredientBatch::query()->find($batch->getKey());

            if ($fresh === null) {
                throw new RuntimeException('Batch tidak ditemukan.');
            }

            $amount = $this->money($data['amount'] ?? null, 'Jumlah pembayaran');

            if ($amount <= 0) {
                throw new InvalidArgumentException('Jumlah pembayaran harus lebih dari 0.');
            }

            $totalCost = (float) ($fresh->total_cost ?? 0);
            $totalPaid = (float) $fresh->batchPayments()->sum('amount');
            $remaining = $totalCost - $totalPaid;

            if ($amount > $remaining + self::MONEY_EPSILON) {
                throw new InvalidArgumentException('Jumlah pembayaran melebihi sisa utang.');
            }

            return $fresh->batchPayments()->create([
                'amount' => $amount,
                'payment_date' => $data['payment_date'] ?? now(),
                'payment_method' => $data['payment_method'] ?? PaymentMethod::Cash->value,
            ]);
        };

        // createBatch() already owns a transaction; a standalone caller gets
        // exactly one wrapper, never both.
        if (DB::connection()->transactionLevel() > 0) {
            return $unit();
        }

        return SqliteRetry::run(fn (): BatchPayment => DB::transaction($unit, 1));
    }

    /**
     * Optimistic lock check: the row shown by the page must still have the
     * quantity it was loaded with. The immediate transaction then serialises
     * the read and the following write.
     */
    private function assertQuantityUnchanged(IngredientBatch $expected, IngredientBatch $fresh): void
    {
        $expectedQuantity = (float) $expected->getRawOriginal('quantity');
        $freshQuantity = (float) $fresh->getRawOriginal('quantity');

        if (abs($expectedQuantity - $freshQuantity) >= self::QUANTITY_EPSILON) {
            throw new BatchConcurrentModificationException;
        }
    }

    private function quantity(mixed $value): float
    {
        return $this->number($value, 'Jumlah batch');
    }

    private function money(mixed $value, string $field): float
    {
        return $this->number($value ?? 0, $field);
    }

    private function number(mixed $value, string $field): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                throw new InvalidArgumentException("{$field} wajib diisi.");
            }

            if (is_numeric($value)) {
                return (float) $value;
            }

            // Accept the Indonesian decimal comma when the value is not already
            // normalized by NumericInput.
            $normalized = str_replace(',', '.', $value);

            if (is_numeric($normalized)) {
                return (float) $normalized;
            }
        }

        throw new InvalidArgumentException("{$field} tidak valid.");
    }

    private function assertNonNegative(float $value, string $field): void
    {
        if ($value < 0) {
            throw new InvalidArgumentException("{$field} tidak boleh negatif.");
        }
    }
}
