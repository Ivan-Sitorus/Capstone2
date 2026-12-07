<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\Concerns\HasPublicId;
use App\Support\DbDialect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

class Order extends Model
{
    use HasFactory, HasPublicId, HasUuids;

    /**
     * Unique constraint yang aman dipulihkan dengan membuat ulang
     * kode pesanan pada percobaan berikutnya.
     *
     * @var list<string>
     */
    protected const RETRYABLE_UNIQUE_COLUMNS = ['order_code', 'receipt_token'];

    /** Jumlah maksimum percobaan menyimpan pesanan dengan kode yang dapat dipakai. */
    protected const MAX_CODE_ATTEMPTS = 5;

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($order) {
            $order->order_code ??= static::generateCode();
        });
    }

    /**
     * Buat pesanan baru, ulangi hanya saat kode pesanan yang dihasilkan (atau
     * token struk) menabrak unique constraint. Kegagalan lain dibiarkan naik
     * tanpa diubah, dan percobaan ulang dibatasi agar kode yang macet permanen
     * tidak berputar selamanya.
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
     * Jalankan callback yang diberikan, ulangi hanya saat pelanggaran
     * unique constraint menunjuk kode pesanan atau token struk. Callback harus
     * menyimpan kode baru pada setiap pemanggilan (hook creating model
     * membuat ulang kode untuk instance baru).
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
                        "Gagal membuat kode pesanan unik setelah {$maxAttempts} percobaan.",
                        0,
                        $e,
                    );
                }
            }
        }
    }

    /**
     * Tentukan apakah pelanggaran unik disebabkan constraint kode pesanan /
     * token struk yang dapat dicoba ulang, bukan kolom lain.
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

    public function uniqueIds(): array
    {
        return ['receipt_token'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Bangun kode pesanan berikutnya yang mudah dibaca (mis. "ORD-270926-0001").
     *
     * Urutan diturunkan dari sufiks numerik tertinggi yang sudah tersimpan
     * untuk hari ini, bukan dari jumlah baris, sehingga celah akibat penghapusan
     * tidak membuat kode yang pernah dipakai diberikan lagi. Keunikan pada
     * penyisipan bersamaan dijamin oleh indeks unik order_code ditambah loop
     * percobaan ulang di create()/retryOnCodeCollision().
     */
    public static function generateCode(): string
    {
        $date = now();
        $prefix = 'ORD-'.$date->format('dmy').'-';
        $offset = strlen($prefix) + 1;

        $row = static::query()
            ->where('order_code', 'like', $prefix.'%')
            ->selectRaw('COALESCE(MAX('.DbDialect::integerCast("SUBSTR(order_code, {$offset})").'), 0) AS max_suffix')
            ->first();

        $next = (int) ($row?->max_suffix ?? 0) + 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    protected $fillable = [
        'order_code',
        'customer_name',
        'phone',
        'table_id',
        'cashier_id',
        'status',
        'order_type',
        'payment_method',
        'payment_proof',
        'rejection_note',
        'qris_note',
        'total_amount',
        'processed_by',
        'processed_at',
        'completed_at',
        'cancelled_at',
        'receipt_token',
        'qris_resubmit_attempts',
        'qris_status',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'integer',
            'qris_resubmit_attempts' => 'integer',
            'status' => OrderStatus::class,
            'order_type' => OrderType::class,
            'payment_method' => PaymentMethod::class,
            'qris_status' => QrisStatus::class,
            'processed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function cafeTable(): BelongsTo
    {
        return $this->belongsTo(CafeTable::class, 'table_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function isCashPending(): bool
    {
        return $this->status === OrderStatus::Pending && $this->payment_method === PaymentMethod::Cash;
    }

    public function isQrisPending(): bool
    {
        return $this->status === OrderStatus::Pending && $this->payment_method === PaymentMethod::Qris;
    }

    public function isActive(): bool
    {
        return $this->status !== OrderStatus::Completed && $this->status !== OrderStatus::Cancelled;
    }

    /**
     * Jumlah pesanan pending yang perlu perhatian kasir.
     * Sumber kebenaran tunggal: dipakai badge sidebar dan endpoint hitung.
     */
    public static function cashierPendingCount(): int
    {
        return static::where('status', OrderStatus::Pending)
            ->cashierVisible()
            ->count();
    }

    /**
     * Pesanan yang harus terlihat kasir: semua pesanan kasir ditambah pesanan
     * QR tunai/QRIS (bukti QRIS opsional).
     */
    public function scopeCashierVisible(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('order_type', OrderType::Cashier->value)
            ->orWhere(fn (Builder $q2) => $q2->where('order_type', OrderType::Qr->value)
                ->where(fn (Builder $q3) => $q3->where('payment_method', PaymentMethod::Cash->value)
                    ->orWhere('payment_method', PaymentMethod::Qris->value)
                )
            ));
    }

    public function scopeByReceiptToken(Builder $query, string $token): Builder
    {
        return $query->where('receipt_token', $token);
    }

    public function isQrisResubmitable(): bool
    {
        return $this->qris_resubmit_attempts < 3 && $this->qris_status === QrisStatus::Rejected;
    }

    public function orderPayments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    /**
     * Total pembayaran yang masih berlaku (baris void tidak dihitung).
     * Pesanan non-utang dianggap lunas karena uang sudah diterima di kasir.
     */
    public function getPaidAmountAttribute(): int
    {
        if ($this->payment_method !== PaymentMethod::PayLater) {
            return (int) $this->total_amount;
        }

        if ($this->relationLoaded('orderPayments')) {
            return (int) $this->orderPayments->whereNull('voided_at')->sum('amount');
        }

        return (int) $this->orderPayments()->whereNull('voided_at')->sum('amount');
    }

    public function getRemainingAmountAttribute(): int
    {
        return max(0, (int) $this->total_amount - $this->paid_amount);
    }

    public function getIsPaidAttribute(): bool
    {
        return $this->remaining_amount === 0;
    }

    public function recalculatePaymentStatus(): void
    {
        if ($this->payment_method !== PaymentMethod::PayLater) {
            return;
        }

        // Pesanan batal tidak boleh berubah menjadi lunas hanya karena ada
        // pembayaran lama yang belum di-void.
        if ($this->status === OrderStatus::Cancelled) {
            return;
        }

        $this->load('orderPayments');

        $totalPaid = (float) $this->orderPayments->whereNull('voided_at')->sum('amount');

        if ($totalPaid > (float) $this->total_amount) {
            throw new RuntimeException('Total pembayaran melebihi harga pesanan.');
        }

        $this->status = $totalPaid >= (float) $this->total_amount
            ? OrderStatus::Completed
            : OrderStatus::Unpaid;

        $this->saveQuietly();
    }

    public function getReceiptUrlAttribute(): string
    {
        return url('/struk-pesanan/'.$this->receipt_token);
    }

    /**
     * URL sementara untuk melihat bukti QRIS di disk privat. Ditandatangani dan
     * hanya berlaku 5 menit agar path file tidak pernah menjadi URL publik.
     */
    public function getPaymentProofUrlAttribute(): ?string
    {
        if (! $this->payment_proof) {
            return null;
        }

        return URL::temporarySignedRoute(
            'kasir.order.qris.proof',
            now()->addMinutes(5),
            ['order' => $this->id],
        );
    }
}
