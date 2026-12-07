<?php

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Audit trail for credential and admin events. Every event is logged and, when
 * the P2-04 `audit_events` table is available, also persisted there. A broken
 * database or missing table must never block authentication: persistence
 * failures fall back to the log channel and an explicit alert entry.
 *
 * Plaintext passwords, reset tokens, temporary passwords, and recovery codes
 * are redacted recursively before either sink sees them.
 *
 * Transaction: no.
 * Side effects: audit_events table, log channel `auth.*`.
 * Caller: PasswordResetService, RecoveryCodeService, AuthController,
 * RecoveryLoginController, InvalidateSessionsOnPasswordReset, admin user
 * management (recordUserRoleChanged/recordUserStatusChanged contract).
 */
class AuthAuditLogger
{
    /**
     * AndroidOwnerLogin already writes this event to audit_events itself.
     * Skipping the generic sink keeps one row for one auto-login while the
     * logger still writes the file-log fallback.
     */
    private const CALLER_OWNED_DB_EVENTS = ['device.auto_login'];

    /**
     * Full key names whose values must never reach a log line or audit row.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'temporary_password',
        'remember_token',
        'token',
        'reset_token',
        'recovery_code',
        'code',
        'code_hash',
        'secret',
    ];

    private const REDACTED = '[redacted]';

    /**
     * @param  array<string, mixed>  $context
     */
    public function record(string $event, array $context = []): void
    {
        $context = $this->redact($context);
        $request = app()->bound('request') && request()->hasSession() ? request() : null;

        $actorId = $context['actor_id'] ?? $request?->user()?->getAuthIdentifier();
        $subjectId = $context['subject_id'] ?? $context['user_id'] ?? null;
        $subjectType = $context['subject_type'] ?? ($subjectId === null ? null : User::class);

        $metadata = [
            'actor_id' => $actorId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'ip' => $context['ip'] ?? $request?->ip(),
            'user_agent' => Str::limit((string) ($context['user_agent'] ?? $request?->userAgent()), 255, ''),
            'request_id' => Str::limit((string) ($context['request_id'] ?? $request?->header('X-Request-Id')), 64, ''),
        ];

        Log::info('auth.'.$event, [
            'event' => $event,
            ...$metadata,
            'context' => $context,
        ]);

        try {
            // Caller-owned events already write the same row; never duplicate.
            if (in_array($event, self::CALLER_OWNED_DB_EVENTS, true)) {
                return;
            }

            if (! Schema::hasTable('audit_events')) {
                Log::warning('auth.audit.table_missing', [
                    'event' => $event,
                    'message' => 'audit_events is not available; the event remains in the log fallback.',
                ]);

                return;
            }

            DB::table('audit_events')->insert([
                'occurred_at' => now(),
                'event' => Str::limit($event, 100, ''),
                'actor_id' => $actorId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'ip' => $metadata['ip'],
                'user_agent' => $metadata['user_agent'],
                'request_id' => $metadata['request_id'],
                'context' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (Throwable $exception) {
            // D9a: file logs are not permanent audit evidence, so the fallback
            // is explicit and remains alertable instead of being swallowed.
            Log::error('auth.audit.persist_failed', [
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Persist an admin role change. The Filament user table is outside the
     * P9-02 file ownership; this method is the audit contract that the admin
     * layer calls after a successful save.
     */
    public function recordUserRoleChanged(User $actor, User $target, UserRole $from, UserRole $to): void
    {
        $this->record('admin.user_role_changed', [
            'user_id' => $target->getKey(),
            'actor_id' => $actor->getKey(),
            'from' => $from->value,
            'to' => $to->value,
        ]);
    }

    /**
     * Persist an admin status change (activation/deactivation) with the same
     * actor/subject shape as role changes.
     */
    public function recordUserStatusChanged(User $actor, User $target, UserStatus $from, UserStatus $to): void
    {
        $this->record('admin.user_status_changed', [
            'user_id' => $target->getKey(),
            'actor_id' => $actor->getKey(),
            'from' => $from->value,
            'to' => $to->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function redact(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            $normalizedKey = is_string($key) ? strtolower($key) : '';

            if ($normalizedKey !== '' && $this->isSensitiveKey($normalizedKey)) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            $clean[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $clean;
    }

    private function isSensitiveKey(string $key): bool
    {
        return in_array($key, self::SENSITIVE_KEYS, true)
            || str_ends_with($key, '_password')
            || str_ends_with($key, '_token')
            || str_ends_with($key, '_secret');
    }
}
