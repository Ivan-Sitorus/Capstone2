<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hold placed on menu servings while a QR order waits for payment/confirmation.
 *
 * The reservation does not move ingredient batches; it only reduces the
 * availability reported by MenuStockService until it is consumed (at order
 * confirmation time, together with the batch deduction) or released
 * (cancellation or TTL expiry).
 *
 * Transaction: written inside the caller's transaction.
 * Side effects: availability reads for the reserved menu.
 * Caller: StockReservationService only.
 */
class StockReservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'menu_id',
        'quantity',
        'status',
        'expires_at',
        'consumed_at',
        'released_at',
        'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'status' => ReservationStatus::class,
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '>', now());
    }
}
