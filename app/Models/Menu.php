<?php

namespace App\Models;

use App\Enums\MenuStatus;
use App\Services\MenuImageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Menu extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'category_id',
        'name',
        'price',
        'cost_price',
        'discounted_price',
        'image',
        'status',
    ];

    protected $appends = ['image_url'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'cost_price' => 'integer',
            'discounted_price' => 'integer',
            'status' => MenuStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::forceDeleting(function (self $menu): void {
            app(MenuImageService::class)->delete($menu->image);
        });
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image ? url('storage/'.$this->image) : null;
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', MenuStatus::Active);
    }

    public function scopeInactive(Builder $query): void
    {
        $query->where('status', MenuStatus::Inactive);
    }

    /**
     * Hitung berapa porsi yang dapat dibuat dari stok saat ini.
     * BUKAN accessor, harus dipanggil eksplisit saat tampilan stok dibutuhkan.
     * Gunakan dengan batch yang di-eager-load untuk menghindari query N+1.
     */
    public function computeAvailableServings(): ?float
    {
        $ingredients = $this->menuIngredients()->with('ingredient')->get();
        if ($ingredients->isEmpty()) {
            return null;
        }
        $minServings = null;
        foreach ($ingredients as $mi) {
            if (! $mi->ingredient) {
                continue;
            }
            $totalStock = (float) $mi->ingredient->batches()
                ->where('quantity', '>', 0)
                ->where(function ($q) {
                    $q->whereNull('expiry_date')
                        ->orWhereDate('expiry_date', '>', now())
                        ->orWhere('allow_expired_usage', true);
                })
                ->sum('quantity') ?: 0;
            $needed = (float) $mi->quantity_used;
            $servings = $needed > 0 ? (int) ($totalStock / $needed) : 0;
            if ($minServings === null || $servings < $minServings) {
                $minServings = $servings;
            }
        }

        return $minServings ?? 0;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function ingredients(): BelongsToMany
    {
        return $this->belongsToMany(Ingredient::class, 'menu_ingredients')
            ->withPivot('quantity_used');
    }

    public function menuIngredients(): HasMany
    {
        return $this->hasMany(MenuIngredient::class);
    }

    public function hasRecipe(): bool
    {
        return $this->menuIngredients()->exists();
    }

    public function hasValidDiscountedPrice(): bool
    {
        return $this->discounted_price !== null
            && $this->discounted_price > 0
            && $this->discounted_price < $this->price;
    }

    /**
     * Harga yang benar-benar dibayar pelanggan/kasir. Diskon hanya berlaku bila
     * menu punya `discounted_price` yang valid dan pemesan memilih akses diskon.
     */
    public function priceFor(bool $hasDiscountAccess): int
    {
        return $hasDiscountAccess && $this->hasValidDiscountedPrice()
            ? (int) $this->discounted_price
            : (int) $this->price;
    }

    public function getEffectivePriceAttribute(): int
    {
        return $this->hasValidDiscountedPrice()
            ? (int) $this->discounted_price
            : (int) $this->price;
    }
}
