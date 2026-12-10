<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Stable identity keys for named rate limiters.
 *
 * On Vercel `$request->ip()` is the ingress proxy address while
 * `TRUSTED_PROXIES` is empty, so IP-based keys collapse every client into one
 * bucket. Keys are derived from the identity that actually owns the action
 * (email, user id, or customer table/session) instead. Identity fields are
 * normalised and hashed so the key is stable, case-insensitive, and does not
 * leak the raw email into storage. When an expected identity is missing the
 * key falls back to a constant instead of returning null, so the limiter is
 * never silently disabled.
 */
final class RateLimitKey
{
    public static function login(string $guard, mixed $email): string
    {
        return 'login|'.$guard.'|'.self::emailHash($email);
    }

    public static function email(string $scope, mixed $email): string
    {
        return $scope.'|'.self::emailHash($email);
    }

    public static function user(Request $request): string
    {
        $user = $request->user() ?? $request->user('admin');
        $id = $user?->getAuthIdentifier();

        return 'user|'.($id === null || $id === '' ? 'missing' : (string) $id);
    }

    /**
     * Customer API identity: the scanned cafe table, then a session that has
     * already bound a customer identity, then one constant bucket.
     *
     * The table id and the bound phone live in the server-side session (bound
     * by the entry and order routes), not in a client-supplied field, so a
     * caller cannot choose an arbitrary bucket per request. A bare session id
     * is not an identity: `customer.session` starts a session on every API
     * request, so an anonymous caller can drop the cookie and receive a fresh
     * id for every request. Requests without a table or bound identity
     * therefore share one constant bucket, matching the limiter rule that a
     * missing identity must never disable the limit.
     */
    public static function customer(Request $request): string
    {
        if (! $request->hasSession()) {
            return 'customer|no-table';
        }

        $session = $request->session();
        $table = $session->get(CustomerSession::TABLE_KEY);

        if (is_int($table) || (is_string($table) && ctype_digit($table))) {
            return 'customer-table|'.$table;
        }

        $phone = $session->get(CustomerSession::PHONE_KEY);

        if (is_string($phone) && trim($phone) !== '') {
            $id = $session->getId();

            if (is_string($id) && $id !== '') {
                return 'customer-session|'.hash('sha256', $id);
            }
        }

        return 'customer|no-table';
    }

    public static function emailHash(mixed $email): string
    {
        $normalized = is_string($email) ? Str::lower(trim($email)) : '';

        return $normalized === '' ? 'missing' : hash('sha256', $normalized);
    }
}
