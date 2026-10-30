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
 * Side effects: password_recovery_codes, users, audit log.
 * Caller: UserTable, RecoveryLoginController, GenerateRecoveryCodes.
 */
class RecoveryCodeService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 12;

    public function __construct(private readonly AuthAuditLogger $audit) {}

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

        for ($i = 0; $i < $count; $i++) {
            $code = $this->randomCode();
            $codes[] = $code;
            $hashes[] = [
                'user_id' => $user->getKey(),
                'code_hash' => Hash::make($this->normalize($code)),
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
        ]);

        return $codes;
    }

    /**
     * Pakai kode tepat sekali. Update bersyarat `whereNull('used_at')`
     * membuat dua login bersamaan tidak dapat memakai kode yang sama.
     */
    public function redeem(User $user, string $code): bool
    {
        $normalized = $this->normalize($code);

        if (strlen($normalized) !== self::CODE_LENGTH) {
            return false;
        }

        $codes = PasswordRecoveryCode::query()
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->get();

        foreach ($codes as $candidate) {
            if (! Hash::check($normalized, $candidate->code_hash)) {
                continue;
            }

            $consumed = PasswordRecoveryCode::query()
                ->whereKey($candidate->getKey())
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            if ($consumed !== 1) {
                return false;
            }

            $user->forceFill(['must_change_password' => true])->save();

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

    private function randomCode(): string
    {
        $characters = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $characters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($characters, 4));
    }
}
