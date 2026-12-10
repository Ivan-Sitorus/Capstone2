<?php

namespace App\Services\Auth;

use App\Enums\Capability;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\CashierPasswordReset;
use App\Profiles\ProfileManager;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * Alur reset kata sandi online (broker Laravel) dan offline (kata sandi
 * sementara oleh admin). Token broker selalu single-use dan kedaluwarsa sesuai
 * config auth.passwords.users.
 *
 * Transaction: no (setiap langkah menulis tabelnya sendiri).
 * Side effects: users, password_reset_tokens, sessions, mail notification,
 * audit_events.
 * Caller: PasswordResetController, PasswordChangeController, UserTable, AdminRecover.
 */
class PasswordResetService
{
    public function __construct(
        private readonly AuthAuditLogger $audit,
        private readonly AuthSessionInvalidator $sessions,
        private readonly ProfileManager $profiles,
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

                $this->deliver($user, $notification);

                $this->audit->record('password.reset_link_sent', [
                    'user_id' => $user->getKey(),
                    'channel' => 'cashier',
                ]);
            },
        );
    }

    /**
     * Profil tanpa capability queue (Vercel/Android) tidak punya worker,
     * sehingga `notify()` akan menumpuk job selamanya. `notifyNow()`
     * melewati ShouldQueue dan tetap memakai channel mail yang sama.
     *
     * Kegagalan pengiriman tidak boleh menjadi 500: pada email terdaftar itu
     * membedakannya dari email tak dikenal (enumerasi akun) sekaligus
     * menggagalkan audit. Kegagalan dicatat ke log tanpa alamat email atau
     * token, lalu pemanggil tetap mencatat event audit yang sama.
     */
    private function deliver(User $user, CashierPasswordReset $notification): void
    {
        try {
            if ($this->profiles->can(Capability::Queue)) {
                $user->notify($notification);

                return;
            }

            $user->notifyNow($notification);
        } catch (Throwable $exception) {
            Log::warning('auth.password_reset.mail_failed', [
                'user_id' => $user->getKey(),
                'channel' => 'cashier',
                'exception' => $exception::class,
                'error' => Str::limit(
                    str_replace($user->getEmailForPasswordReset(), '[redacted]', $exception->getMessage()),
                    500,
                ),
            ]);
        }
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
     *
     * Guard backend menolak reset diri sendiri dari panel, reset akun admin
     * lain, dan reset oleh aktor yang bukan admin aktif. Pemulihan akun admin
     * memakai kode pemulihan atau `admin:recover` (actor null) karena perintah
     * itu hanya berjalan di CLI local/testing.
     */
    public function resetToTemporaryPassword(User $target, ?User $actor = null): string
    {
        $this->ensureAdminResetAllowed($target, $actor);

        $temporaryPassword = Str::password(20, symbols: false);

        $target->forceFill([
            'password' => $temporaryPassword,
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        $this->forgetResetTokens($target);
        $this->sessions->invalidateFor($target);

        $this->audit->record($actor === null ? 'password.temporary_reset' : 'admin.password_reset', [
            'user_id' => $target->getKey(),
            'actor_id' => $actor?->getKey(),
            'channel' => $actor === null ? 'console' : 'admin',
            'target_role' => $target->role->value,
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

    /**
     * Backend guard for the admin reset action. The Filament table still owns
     * the visible confirmation; this prevents a service/miswired action from
     * resetting the acting admin or a non-admin actor from issuing resets.
     */
    private function ensureAdminResetAllowed(User $target, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        $reason = null;

        if (! $actor->isActive() || $actor->role !== UserRole::Admin) {
            $reason = 'actor_not_admin';
        } elseif ($actor->is($target)) {
            $reason = 'self';
        } elseif ($target->role === UserRole::Admin && $target->isActive() && $this->activeAdminCount() <= 1) {
            $reason = 'last_admin';
        } elseif ($target->role === UserRole::Admin) {
            // An admin must not take over a peer account from the panel. Use
            // the target's recovery code or the CLI `admin:recover` path.
            $reason = 'admin_target';
        }

        if ($reason === null) {
            return;
        }

        $this->audit->record('admin.password_reset_blocked', [
            'user_id' => $target->getKey(),
            'actor_id' => $actor->getKey(),
            'reason' => $reason,
        ]);

        throw ValidationException::withMessages([
            'user' => match ($reason) {
                'self' => 'Tidak dapat mereset kata sandi akun sendiri dari panel admin. Gunakan halaman ubah kata sandi.',
                'last_admin' => 'Admin aktif terakhir tidak dapat direset dari panel. Gunakan admin:recover dari CLI.',
                'admin_target' => 'Akun admin lain tidak dapat direset dari panel. Gunakan kode pemulihan admin atau admin:recover dari CLI.',
                default => 'Hanya admin aktif yang dapat mereset kata sandi pengguna lain.',
            },
        ]);
    }

    private function activeAdminCount(): int
    {
        return User::query()
            ->where('role', UserRole::Admin->value)
            ->where('status', UserStatus::Active->value)
            ->count();
    }

    private function forgetResetTokens(User $user): void
    {
        DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
            ->where('email', $user->getEmailForPasswordReset())
            ->delete();
    }
}
