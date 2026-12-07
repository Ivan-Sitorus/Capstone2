<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasPublicId;

    protected $fillable = [
        'order_id',
        'menu_id',
        'item_position',
        'quantity',
        'unit_price',
        'cost_price',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'item_position' => 'integer',
            'unit_price' => 'integer',
            'cost_price' => 'integer',
            'subtotal' => 'integer',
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
}
