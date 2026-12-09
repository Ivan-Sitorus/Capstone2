<?php

namespace App\Support;

/**
 * Process-local throttle for opportunistic maintenance work.
 *
 * State is static on purpose: a PHP-FPM/queue worker process reuses the class
 * table across requests, while a new process starts with an empty gate. The
 * gate is a cost guard, never a correctness lock. Callers must still make the
 * work idempotent because several processes can run it at the same time.
 */
final class OpportunisticThrottle
{
    /** @var array<string, int> last allowed timestamp per key */
    private static array $lastAllowedAt = [];

    private function __construct() {}

    /**
     * Consume the gate when the interval elapsed.
     *
     * A clock that moves backwards (test time travel, NTP correction) is
     * treated as a fresh window so a stale future timestamp cannot block
     * opportunistic work forever.
     */
    public static function allows(string $key, int $intervalSeconds): bool
    {
        $now = (int) now()->getTimestamp();
        $last = self::$lastAllowedAt[$key] ?? null;

        if ($last !== null && $now >= $last && ($now - $last) < max(0, $intervalSeconds)) {
            return false;
        }

        self::$lastAllowedAt[$key] = $now;

        return true;
    }

    public static function forget(string $key): void
    {
        unset(self::$lastAllowedAt[$key]);
    }

    public static function flush(): void
    {
        self::$lastAllowedAt = [];
    }
}
