<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kode pemulihan akun staff. Hanya hash bcrypt yang disimpan; plaintext
 * ditampilkan sekali saat dibuat dan tidak pernah dapat dibaca kembali.
 */
class PasswordRecoveryCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'code_hash',
        'used_at',
        'expires_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    /**
     * Null expires_at is a legacy row created before P9-02. It stays usable
     * until the separate backfill command assigns an expiry; only an explicit
     * past timestamp is rejected here.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isRedeemable(): bool
    {
        return ! $this->isUsed() && ! $this->isExpired();
    }
}
