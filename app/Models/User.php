<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Concerns\HasPublicId;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory;
    use HasPublicId;
    use Notifiable;

    protected $attributes = [
        'status' => 'active',
    ];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->role === UserRole::Admin && $this->isActive();
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        'must_change_password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Kontrak P1-05: email disimpan lowercase agar unique index
     * `LOWER(email)` dan pencarian auth memakai nilai kanonik yang sama.
     */
    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value === null ? null : strtolower(trim($value));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'role' => UserRole::class,
            'status' => UserStatus::class,
        ];
    }

    public function requiresPasswordChange(): bool
    {
        return (bool) $this->must_change_password;
    }

    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(PasswordRecoveryCode::class);
    }

    public function cashierOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'cashier_id');
    }

    public function processedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'processed_by');
    }

    public function reportedStockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class, 'reported_by');
    }
}
