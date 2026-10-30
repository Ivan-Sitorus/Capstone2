<?php

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\CashierPasswordReset;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Alur reset kata sandi online (broker Laravel) dan offline (kata sandi
 * sementara oleh admin). Token broker selalu single-use dan kedaluwarsa sesuai
 * config auth.passwords.users.
 *
 * Transaction: no (setiap langkah menulis tabelnya sendiri).
 * Side effects: users, password_reset_tokens, sessions, mail notification, audit log.
 * Caller: PasswordResetController, PasswordChangeController, UserTable, AdminRecover.
 */
class PasswordResetService
{
    public function __construct(
        private readonly AuthAuditLogger $audit,
        private readonly AuthSessionInvalidator $sessions,
    ) {}

    /**
     * Kirim tautan reset hanya untuk kasir aktif. Pemanggil tetap memberi
     * respons generik, sehingga email yang tidak terdaftar tidak dapat
     * dibedakan dari email yang terdaftar.
     */
    public function sendCashierLink(#[SensitiveParameter] string $email): void
    {
        Password::broker()->sendResetLink(
            ['email' => $email],
            function (CanResetPassword $user, #[SensitiveParameter] string $token): void {
                if (! $user instanceof User
                    || $user->role !== UserRole::Cashier
                    || ! $user->isActive()) {
                    return;
                }

                $notification = new CashierPasswordReset($token);
                $notification->url = route('kasir.reset.form', [
                    'token' => $token,
                    'email' => $user->email,
                ]);

                $user->notify($notification);

                $this->audit->record('password.reset_link_sent', [
                    'user_id' => $user->getKey(),
                    'channel' => 'cashier',
                ]);
            },
        );
    }

    /**
     * @param  array{email: string, password: string, password_confirmation: string, token: string}  $credentials
     * @return string salah satu konstanta Password::
     */
    public function resetCashierPassword(#[SensitiveParameter] array $credentials): string
    {
        return Password::broker()->reset(
            $credentials,
            function (User $user, #[SensitiveParameter] string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'must_change_password' => false,
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            },
        );
    }

    /**
     * Reset offline oleh admin: kata sandi sementara dikembalikan sekali untuk
     * ditampilkan, pengguna wajib menggantinya saat login berikutnya, semua
     * sesi lama diputus, dan tautan reset lama dibatalkan.
     */
    public function resetToTemporaryPassword(User $target, ?User $actor = null): string
    {
        $temporaryPassword = Str::password(20, symbols: false);

        $target->forceFill([
            'password' => $temporaryPassword,
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        $this->forgetResetTokens($target);
        $this->sessions->invalidateFor($target);

        $this->audit->record('password.temporary_reset', [
            'user_id' => $target->getKey(),
            'actor_id' => $actor?->getKey(),
            'channel' => $actor === null ? 'console' : 'admin',
        ]);

        return $temporaryPassword;
    }

    public function changeOwnPassword(User $user, #[SensitiveParameter] string $newPassword, ?string $keepSessionId = null): void
    {
        $user->forceFill([
            'password' => $newPassword,
            'must_change_password' => false,
            'remember_token' => Str::random(60),
        ])->save();

        $this->forgetResetTokens($user);
        $this->sessions->invalidateFor($user, $keepSessionId);

        $this->audit->record('password.changed', [
            'user_id' => $user->getKey(),
        ]);
    }

    public function passwordMatches(User $user, #[SensitiveParameter] string $password): bool
    {
        return Hash::check($password, $user->getAuthPassword());
    }

    private function forgetResetTokens(User $user): void
    {
        DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
            ->where('email', $user->getEmailForPasswordReset())
            ->delete();
    }
}
