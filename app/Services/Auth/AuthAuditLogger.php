<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Log;

/**
 * Audit trail for credential events. Never pass plaintext passwords, reset
 * tokens, or recovery codes to this logger.
 *
 * Transaction: no.
 * Side effects: log channel `auth.*`.
 * Caller: PasswordResetService, RecoveryCodeService, InvalidateSessionsOnPasswordReset.
 */
class AuthAuditLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function record(string $event, array $context = []): void
    {
        Log::info('auth.'.$event, $context);
    }
}
