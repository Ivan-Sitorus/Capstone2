<?php

namespace App\Services;

use App\Enums\BatchMode;
use App\Enums\MovementType;
use App\Enums\SourceType;
use App\Exceptions\InsufficientStockException;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\Order;
use App\Models\StockMovement;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;

/**
 * Pemotongan dan penyesuaian stok bahan dari batch, plus pengecekan ketersediaan.
 *
 * Transaction: yes (processSaleForOrder, decreaseStockForOrder, decreaseStockForIngredient).
 * SQLite has no row locks. Every read-check-write unit runs in the configured
 * `BEGIN IMMEDIATE` transaction, batch decrements are conditional updates with
 * an affected-row check, and SQLITE_BUSY is retried by SqliteRetry.
 * Side effects: ingredients, ingredient_batches, stock_movements.
 * Caller: order actions, OrderProcessingService, ReceivableService, StockReconciliationService.
 */
class InventoryService
{
    private const QUANTITY_EPSILON = 0.000001;

    public function __construct(
        private readonly UnitConversionService $unitConversion = new UnitConversionService,
    ) {}

    public function processSaleForOrder(Order $order): array
    {
        return SqliteRetry::run(function () use ($order): array {
            return DB::transaction(function () use ($order): array {
                $alreadyProcessed = StockMovement::query()
                    ->where('order_id', $order->id)
                    ->where('movement_type', MovementType::Sale)
                    ->exists();

                if ($alreadyProcessed) {
                    return [
                        'success' => true,
                        'message' => 'Stok penjualan untuk order ini sudah diproses sebelumnya',
                        'changes' => [],
                        'skipped' => true,
                    ];
                }

                $order->loadMissing('items');

                $items = $order->items
                    ->map(function ($orderItem) use ($order) {
                        return [
                            'menu_id' => (int) $orderItem->menu_id,
                            'quantity' => (int) $orderItem->quantity,
                            'order_id' => $order->id,
                            'order_item_id' => $orderItem->id,
                            'reference' => $order->order_code,
                            'usage_date' => $order->created_at?->toDateString(),
                        ];
                    })
                    ->all();

                if (empty($items)) {
                    return [
                        'success' => true,
                        'message' => 'Order tidak memiliki item untuk diproses',
                        'changes' => [],
                        'skipped' => true,
                    ];
                }

                return $this->deductOrderItems($items);
            }, 1);
        });
    }

    public function decreaseStockForOrder(array $items): array
    {
        return SqliteRetry::run(
            fn (): array => DB::transaction(fn (): array => $this->deductOrderItems($items), 1),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{success: bool, message: string, changes: array<int, array<string, mixed>>}
     */
    private function deductOrderItems(array $items): array
    {
        $stockChanges = [];

        // Muat semua menu dalam satu query untuk menghindari N+1
        $menuIds = array_unique(array_column($items, 'menu_id'));
        $menus = Menu::with(['menuIngredients.ingredient'])
            ->whereIn('id', $menuIds)
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $menu = $menus->get($item['menu_id']) ?? Menu::with('menuIngredients.ingredient')->findOrFail($item['menu_id']);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($quantity <= 0) {
                throw new \InvalidArgumentException(
                    "Jumlah pesanan tidak valid untuk menu '{$menu->name}': quantity harus lebih dari 0"
                );
            }

            $itemContext = [
                'movement_type' => MovementType::Sale,
                'source_type' => SourceType::OrderItem,
                'source_id' => isset($item['order_item_id']) ? (string) $item['order_item_id'] : null,
                'order_id' => $item['order_id'] ?? null,
                'order_item_id' => $item['order_item_id'] ?? null,
                'reference' => $item['reference'] ?? null,
                'usage_date' => $item['usage_date'] ?? null,
            ];

            if ($menu->menuIngredients->isNotEmpty()) {
                foreach ($menu->menuIngredients as $menuIngredient) {
                    $ingredient = $menuIngredient->ingredient;
                    $requiredQuantity = $this->unitConversion->recipeQuantityToStorage(
                        (float) $menuIngredient->quantity_used * $quantity,
                        $menuIngredient->unit,
                        $ingredient->unit,
                    );

                    $deduction = $this->deductIngredientStock(
                        ingredient: $ingredient,
                        requiredQuantity: $requiredQuantity,
                        context: $itemContext
                    );

                    $stockChanges[] = [
                        'ingredient_id' => $ingredient->id,
                        'ingredient_name' => $ingredient->name,
                        'total_deducted' => $requiredQuantity,
                        'unit' => $ingredient->unit,
                        'batches' => $deduction['batch_changes'],
                    ];
                }
            }
        }

        return [
            'success' => true,
            'message' => 'Stok berhasil dikurangi',
            'changes' => $stockChanges,
        ];
    }

    public function decreaseStockForIngredient(int $ingredientId, float $quantity, array $context = []): array
    {
        return SqliteRetry::run(function () use ($ingredientId, $quantity, $context): array {
            return DB::transaction(function () use ($ingredientId, $quantity, $context): array {
                $ingredient = Ingredient::findOrFail($ingredientId);

                return $this->deductIngredientStock($ingredient, $quantity, $context);
            }, 1);
        });
    }

    public function canFulfillOrder(array $items): array
    {
        $insufficient = [];

        foreach ($items as $item) {
            $menu = Menu::with(['menuIngredients.ingredient'])->findOrFail($item['menu_id']);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($quantity <= 0) {
                throw new \InvalidArgumentException(
                    "Jumlah pesanan tidak valid untuk menu '{$menu->name}': quantity harus lebih dari 0"
                );
            }

            if ($menu->menuIngredients->isNotEmpty()) {
                foreach ($menu->menuIngredients as $menuIngredient) {
                    $ingredient = $menuIngredient->ingredient;
                    $requiredQuantity = $this->unitConversion->recipeQuantityToStorage(
                        (float) $menuIngredient->quantity_used * $quantity,
                        $menuIngredient->unit,
                        $ingredient->unit,
                    );

                    $availableQuantity = $ingredient->getTotalStock();

                    if ($availableQuantity < $requiredQuantity) {
                        $insufficient[] = [
                            'ingredient_name' => $ingredient->name,
                            'required' => $requiredQuantity,
                            'available' => $availableQuantity,
                            'unit' => $ingredient->unit,
                        ];
                    }
                }
            }
        }

        return [
            'can_fulfill' => empty($insufficient),
            'insufficient_ingredients' => $insufficient,
        ];
    }

    /**
     * Deduct one ingredient from its batches.
     *
     * Must run inside an immediate transaction. The batch decrement is a
     * conditional `quantity >= deduction` update; a non-1 affected-row count
     * aborts the transaction instead of allowing an oversell. The row is
     * re-read in the same transaction so the stock movement records the value
     * that was actually persisted.
     */
    private function deductIngredientStock(Ingredient $ingredient, float $requiredQuantity, array $context = []): array
    {
        $query = IngredientBatch::where('ingredient_id', $ingredient->id)
            ->where('quantity', '>', 0)
            ->where(function ($q) {
                $q->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>', now())
                    ->orWhere('allow_expired_usage', true);
            });

        match ($ingredient->batch_mode) {
            BatchMode::Fifo => $query
                ->orderByRaw('CASE WHEN received_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('received_at', 'asc')
                ->orderBy('expiry_date', 'asc')
                ->orderBy('id', 'asc'),
            default => $query  // FEFO (default & null fallback)
                ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expiry_date', 'asc')
                ->orderBy('received_at', 'asc')
                ->orderBy('id', 'asc'),
        };

        $batches = $query->get();

        $totalAvailable = (float) $batches->sum('quantity');

        if ($totalAvailable < $requiredQuantity) {
            throw new InsufficientStockException(
                $this->insufficientStockMessage($ingredient, $requiredQuantity, $totalAvailable)
            );
        }

        $remainingToDeduct = $requiredQuantity;
        $batchChanges = [];

        foreach ($batches as $batch) {
            if ($remainingToDeduct <= 0) {
                break;
            }

            $before = (float) $batch->quantity;

            if ($before <= 0) {
                continue;
            }

            $deductFromThisBatch = min($before, $remainingToDeduct);

            $affected = IngredientBatch::query()
                ->whereKey($batch->getKey())
                ->where('quantity', '>=', $deductFromThisBatch)
                ->decrement('quantity', $deductFromThisBatch);

            if ($affected !== 1) {
                // Re-read inside the same transaction; the batch changed under
                // us, so abort rather than deduct from a stale snapshot.
                $available = (float) IngredientBatch::query()
                    ->whereKey($batch->getKey())
                    ->value('quantity');

                throw new InsufficientStockException(
                    $this->insufficientStockMessage($ingredient, $requiredQuantity, $available)
                );
            }

            $after = (float) IngredientBatch::query()
                ->whereKey($batch->getKey())
                ->value('quantity');

            $remainingToDeduct -= $deductFromThisBatch;

            StockMovement::create([
                'ingredient_id' => $ingredient->id,
                'ingredient_batch_id' => $batch->id,
                'order_id' => $context['order_id'] ?? null,
                'order_item_id' => $context['order_item_id'] ?? null,
                'stock_adjustment_id' => $context['stock_adjustment_id'] ?? null,
                'movement_type' => $context['movement_type'] ?? MovementType::Sale->value,
                'source_type' => $context['source_type'] ?? null,
                'source_id' => isset($context['source_id']) ? (string) $context['source_id'] : null,
                'quantity_before' => $before,
                'quantity_change' => -$deductFromThisBatch,
                'quantity_after' => $after,
                'reference' => $context['reference'] ?? null,
            ]);

            $batchChanges[] = [
                'batch_id' => $batch->id,
                'deducted' => $deductFromThisBatch,
                'remaining' => $after,
            ];
        }

        if ($remainingToDeduct > self::QUANTITY_EPSILON) {
            $available = (float) IngredientBatch::query()
                ->where('ingredient_id', $ingredient->id)
                ->where('quantity', '>', 0)
                ->sum('quantity');

            throw new InsufficientStockException(
                $this->insufficientStockMessage($ingredient, $requiredQuantity, $available)
            );
        }

        return [
            'ingredient_id' => $ingredient->id,
            'ingredient_name' => $ingredient->name,
            'total_deducted' => $requiredQuantity,
            'unit' => $ingredient->unit,
            'batch_changes' => $batchChanges,
        ];
    }

    private function insufficientStockMessage(Ingredient $ingredient, float $requiredQuantity, float $available): string
    {
        return "Stok tidak mencukupi untuk bahan '{$ingredient->name}'. ".
            "Dibutuhkan: {$requiredQuantity} {$ingredient->unit->value}, ".
            "Tersedia: {$available} {$ingredient->unit->value}";
    }
}
