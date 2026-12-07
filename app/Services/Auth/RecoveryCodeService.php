<?php

namespace App\Services\Auth;

use App\Models\PasswordRecoveryCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Kode pemulihan sekali pakai untuk login saat kata sandi tidak diketahui dan
 * email tidak tersedia. Plaintext hanya hidup di memori selama pembuatan;
 * database menyimpan hash bcrypt.
 *
 * Transaction: yes untuk generate(); redeem memakai conditional update.
 * Side effects: password_recovery_codes, users, sessions, audit_events.
 * Caller: UserTable, RecoveryLoginController, GenerateRecoveryCodes.
 */
class RecoveryCodeService
{
    public const EXPIRY_DAYS = 180;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 12;

    public function __construct(
        private readonly AuthAuditLogger $audit,
        private readonly AuthSessionInvalidator $sessions,
    ) {}

    /**
     * Buat ulang seluruh kode pengguna. Kode lama (terpakai maupun belum)
     * dihapus agar daftar cetak lama tidak lagi berlaku.
     *
     * @return list<string> plaintext, hanya untuk ditampilkan sekali
     */
    public function generate(User $user, ?User $actor = null, int $count = 8): array
    {
        $codes = [];
        $hashes = [];
        $expiresAt = now()->addDays($this->expiryDays());

        for ($i = 0; $i < $count; $i++) {
            $code = $this->randomCode();
            $codes[] = $code;
            $hashes[] = [
                'user_id' => $user->getKey(),
                'code_hash' => Hash::make($this->normalize($code)),
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::transaction(function () use ($user, $hashes): void {
            PasswordRecoveryCode::query()
                ->where('user_id', $user->getKey())
                ->delete();

            PasswordRecoveryCode::query()->insert($hashes);
        });

        $this->audit->record('recovery_codes.generated', [
            'user_id' => $user->getKey(),
            'actor_id' => $actor?->getKey(),
            'count' => $count,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);

        return $codes;
    }

    /**
     * Pakai kode tepat sekali. Update bersyarat `whereNull('used_at')`
     * membuat dua login bersamaan tidak dapat memakai kode yang sama. Kode
     * dengan expires_at di masa lalu ditolak; baris legacy tanpa expires_at
     * tetap berlaku sampai backfill terpisah dijalankan.
     */
    public function redeem(User $user, string $code): bool
    {
        $normalized = $this->normalize($code);

        if (strlen($normalized) !== self::CODE_LENGTH) {
            return false;
        }

        $now = now();
        $usable = static function ($query) use ($now): void {
            $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
        };

        $codes = PasswordRecoveryCode::query()
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->where($usable)
            ->orderBy('id')
            ->get();

        foreach ($codes as $candidate) {
            if (! $candidate->isRedeemable()) {
                continue;
            }

            if (! Hash::check($normalized, $candidate->code_hash)) {
                continue;
            }

            $consumed = PasswordRecoveryCode::query()
                ->whereKey($candidate->getKey())
                ->whereNull('used_at')
                ->where($usable)
                ->update(['used_at' => $now]);

            if ($consumed !== 1) {
                return false;
            }

            $user->forceFill(['must_change_password' => true])->save();
            $this->sessions->invalidateFor($user);

            $this->audit->record('recovery_codes.redeemed', [
                'user_id' => $user->getKey(),
                'code_id' => $candidate->getKey(),
            ]);

            return true;
        }

        return false;
    }

    public function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /**
     * Default 180 days matches the recovery-code expiry target. A config
     * override is optional; this file intentionally has no config edit.
     */
    private function expiryDays(): int
    {
        return max(1, (int) config('auth.recovery_codes.expire_days', self::EXPIRY_DAYS));
    }

    private function randomCode(): string
    {
        $characters = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $characters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($characters, 4));
    }
}
