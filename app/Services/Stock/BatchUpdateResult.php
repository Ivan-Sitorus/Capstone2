<?php

namespace App\Services\Stock;

use App\Models\IngredientBatch;
use App\Models\StockAdjustment;

/**
 * Outcome of a batch edit. The adjustment is null when the quantity did not
 * change, so the page only shows the automatic adjustment notice when a new
 * stock adjustment row was actually written.
 */
final readonly class BatchUpdateResult
{
    public function __construct(
        public IngredientBatch $batch,
        public ?StockAdjustment $adjustment = null,
        public ?string $quantityNote = null,
    ) {}
}
