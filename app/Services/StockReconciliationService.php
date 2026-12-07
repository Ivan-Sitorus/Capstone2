<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Enums\MovementType;
use App\Enums\SourceType;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Support\CodeGenerator;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Penyesuaian stok manual dan rekonsiliasi selisih bahan.
 *
 * Transaction: yes (createManualAdjustment). The unit runs in the configured
 * SQLite `BEGIN IMMEDIATE` transaction and is retried only for SQLITE_BUSY.
 * Batch increases are conditional updates followed by an in-transaction
 * re-read; decreases delegate to InventoryService's guarded batch deduction.
 * Side effects: stock_adjustments, stock_movements, ingredient_batches.
 * Caller: Filament StockAdjustment and Stock batch pages.
 */
class StockReconciliationService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Kode penyesuaian berikutnya dengan format lama `ADJ-DDMMYY-N`.
     *
     * Nomor urut memakai MAX(SUBSTR(...)) lewat CodeGenerator, bukan
     * COUNT(*) + 1, sehingga celah akibat baris yang dihapus tidak membuat
     * kode yang pernah dipakai diberikan lagi.
     */
    public static function generateAdjustmentCode(): string
    {
        return CodeGenerator::adjustment();
    }

    /**
     * Simpan baris penyesuaian dengan kode yang dialokasikan atomik.
     *
     * Pembacaan nomor urut dan insert berjalan dalam satu transaksi
     * BEGIN IMMEDIATE (CodeGenerator::create). Unique index `code` + retry
     * generator menjadi lapisan kedua bila kode tetap bertabrakan.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createAdjustment(array $attributes): StockAdjustment
    {
        return CodeGenerator::create(
            CodeGenerator::ADJUSTMENT,
            static function (string $code) use ($attributes): StockAdjustment {
                $attributes['code'] = $code;

                return StockAdjustment::create($attributes);
            },
        );
    }

    public function createManualAdjustment(
        ?int $ingredientId = null,
        float $quantity = 0,
        string $adjustmentType = '',
        ?string $reason = null,
        ?int $reportedBy = null,
        ?string $adjustedAt = null,
    ): StockAdjustment {
        if ($quantity <= 0) {
            throw new RuntimeException('Jumlah penyesuaian harus lebih dari 0.');
        }

        if (! in_array($adjustmentType, array_column(AdjustmentType::cases(), 'value'), true)) {
            throw new RuntimeException('Tipe penyesuaian tidak valid.');
        }

        return SqliteRetry::run(fn (): StockAdjustment => DB::transaction(function () use (
            $ingredientId, $quantity, $adjustmentType, $reason, $reportedBy, $adjustedAt,
        ) {
            $ingredient = Ingredient::with('batches')->findOrFail($ingredientId);
            $quantityBefore = (float) $ingredient->getTotalStock();

            if ($adjustmentType === AdjustmentType::Decrease->value) {
                $adjustment = self::createAdjustment([
                    'ingredient_id' => $ingredientId,
                    'adjustment_type' => AdjustmentType::Decrease,
                    'quantity' => -$quantity,
                    'quantity_before' => $quantityBefore,
                    'quantity_after' => $quantityBefore,
                    'reason' => $reason,
                    'reported_by' => $reportedBy,
                    'adjusted_at' => $adjustedAt ?? now(),
                ]);

                $this->inventoryService->decreaseStockForIngredient(
                    ingredientId: $ingredientId,
                    quantity: $quantity,
                    context: [
                        'movement_type' => MovementType::AdjustmentDecrease,
                        'source_type' => SourceType::StockAdjustment,
                        'source_id' => (string) $adjustment->id,
                        'stock_adjustment_id' => $adjustment->id,
                    ]
                );

                $quantityAfter = (float) Ingredient::findOrFail($ingredientId)->getTotalStock();
                $adjustment->update(['quantity_after' => $quantityAfter]);

                return $adjustment;
            }

            $batch = $ingredient->batches()->orderByDesc('received_at')->first();

            if (! $batch) {
                throw new RuntimeException('Tidak ada batch untuk bahan ini. Tambahkan batch terlebih dahulu.');
            }

            $batchBefore = (float) $batch->quantity;

            $affected = IngredientBatch::query()
                ->whereKey($batch->getKey())
                ->where('quantity', $batchBefore)
                ->increment('quantity', $quantity);

            if ($affected !== 1) {
                $fresh = IngredientBatch::query()->whereKey($batch->getKey())->value('quantity');

                throw new RuntimeException(
                    "Batch bahan berubah saat penyesuaian disimpan (stok sekarang: {$fresh})."
                );
            }

            $batchAfter = (float) IngredientBatch::query()
                ->whereKey($batch->getKey())
                ->value('quantity');

            $quantityAfter = (float) Ingredient::findOrFail($ingredientId)->getTotalStock();

            $adjustment = self::createAdjustment([
                'ingredient_id' => $ingredientId,
                'adjustment_type' => AdjustmentType::Increase,
                'quantity' => $quantity,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'reason' => $reason,
                'reported_by' => $reportedBy,
                'adjusted_at' => $adjustedAt ?? now(),
            ]);

            StockMovement::create([
                'ingredient_id' => $ingredientId,
                'ingredient_batch_id' => $batch->id,
                'stock_adjustment_id' => $adjustment->id,
                'movement_type' => MovementType::AdjustmentIncrease,
                'source_type' => SourceType::StockAdjustment,
                'source_id' => (string) $adjustment->id,
                'quantity_before' => $batchBefore,
                'quantity_change' => $quantity,
                'quantity_after' => $batchAfter,
            ]);

            return $adjustment;
        }, 1));
    }
}
