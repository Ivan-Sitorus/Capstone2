<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Menghapus sesi aktif milik pengguna setelah kredensial berubah. Sesi saat
 * ini dapat dipertahankan agar pengguna yang sedang mengganti kata sandi tidak
 * ikut keluar.
 *
 * Transaction: no (satu DELETE).
 * Side effects: sessions table.
 * Caller: PasswordResetService, InvalidateSessionsOnPasswordReset.
 */
class AuthSessionInvalidator
{
    public function invalidateFor(User $user, ?string $keepSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when(
                $keepSessionId !== null,
                fn ($query) => $query->where('id', '!=', $keepSessionId),
            )
            ->delete();
    }
}
