<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\HasPublicId;
use App\Support\DbDialect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

class IngredientBatch extends Model
{
    use HasFactory, HasPublicId, SoftDeletes;

    public $timestamps = false;

    /**
     * Unique constraint yang aman dipulihkan dengan membuat ulang kode batch
     * pada percobaan berikutnya.
     *
     * @var list<string>
     */
    protected const RETRYABLE_UNIQUE_COLUMNS = ['batch_code'];

    /** Jumlah maksimum percobaan menyimpan batch dengan kode yang dapat dipakai. */
    protected const MAX_CODE_ATTEMPTS = 5;

    public function scopeAvailable(Builder $query): void
    {
        $query->where('quantity', '>', 0)
            ->where(function (Builder $q) {
                $q->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>', now())
                    ->orWhere('allow_expired_usage', true);
            });
    }

    protected static function booted(): void
    {
        static::creating(function (self $batch) {
            if (blank($batch->batch_code)) {
                $batch->batch_code = self::generateBatchCode();
            }
        });
    }

    public static function generateBatchCode(): string
    {
        $date = now();
        $prefix = 'BAT-'.$date->format('dmy').'-';
        $offset = strlen($prefix) + 1;

        $row = static::withTrashed()
            ->where('batch_code', 'like', $prefix.'%')
            ->selectRaw('COALESCE(MAX('.DbDialect::integerCast("SUBSTR(batch_code, {$offset})").'), 0) AS max_suffix')
            ->first();

        $next = (int) ($row?->max_suffix ?? 0) + 1;

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Buat batch baru, ulangi hanya saat kode batch yang dihasilkan menabrak
     * unique constraint. Pelanggaran unik lain dibiarkan naik tanpa diubah,
     * dan percobaan ulang dibatasi agar kode yang macet permanen tidak
     * berputar selamanya.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes = [])
    {
        return static::retryOnCodeCollision(
            fn () => static::query()->withSavepointIfNeeded(
                fn () => static::query()->create($attributes)
            )
        );
    }

    /**
     * Jalankan callback yang diberikan, ulangi hanya saat pelanggaran unique
     * constraint menunjuk batch_code. Callback harus menyimpan kode baru pada
     * setiap pemanggilan (hook creating model membuat ulang kode untuk
     * instance baru).
     *
     * @template TReturn
     *
     * @param  callable(int): TReturn  $callback
     * @return TReturn
     */
    public static function retryOnCodeCollision(callable $callback, int $maxAttempts = self::MAX_CODE_ATTEMPTS)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback($attempt);
            } catch (UniqueConstraintViolationException $e) {
                if (! static::isRetryableCodeViolation($e)) {
                    throw $e;
                }

                if ($attempt >= $maxAttempts) {
                    throw new RuntimeException(
                        "Gagal membuat kode batch unik setelah {$maxAttempts} percobaan.",
                        0,
                        $e,
                    );
                }
            }
        }
    }

    /**
     * Tentukan apakah pelanggaran unik disebabkan constraint batch_code yang
     * dapat dicoba ulang, bukan kolom lain.
     */
    protected static function isRetryableCodeViolation(UniqueConstraintViolationException $e): bool
    {
        if (! empty($e->columns)) {
            return (bool) array_intersect($e->columns, static::RETRYABLE_UNIQUE_COLUMNS);
        }

        $index = (string) $e->index;

        if ($index === '') {
            return false;
        }

        foreach (static::RETRYABLE_UNIQUE_COLUMNS as $column) {
            if (str_contains($index, $column)) {
                return true;
            }
        }

        return false;
    }

    protected $fillable = [
        'batch_code',
        'ingredient_id',
        'quantity',
        'expiry_date',
        'received_at',
        'allow_expired_usage',
        'initial_quantity',
        'supplier_name',
        'total_cost',
        'payment_status',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'received_at' => 'datetime',
            'quantity' => 'decimal:3',
            'payment_status' => PaymentStatus::class,
            'allow_expired_usage' => 'boolean',
            'initial_quantity' => 'decimal:3',
            'total_cost' => 'integer',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function batchPayments(): HasMany
    {
        return $this->hasMany(BatchPayment::class);
    }

    public function recalculatePaymentStatus(): void
    {
        $this->load('batchPayments');

        $totalPaid = (float) $this->batchPayments->sum('amount');
        $totalCost = (float) ($this->total_cost ?? 0);

        if ($totalPaid > $totalCost) {
            throw new RuntimeException('Total pembayaran melebihi total harga batch.');
        }

        $this->payment_status = $totalPaid >= $totalCost && $totalCost > 0
            ? PaymentStatus::Paid
            : PaymentStatus::Unpaid;

        $this->saveQuietly();
    }
}
