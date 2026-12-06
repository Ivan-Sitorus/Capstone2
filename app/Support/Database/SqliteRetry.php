<?php

namespace App\Support\Database;

use Closure;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Retries idempotent SQLite write units that fail because the database is busy.
 *
 * The helper only reacts to SQLITE_BUSY (driver code 5) and to SQLite
 * "database is locked/busy" messages. Everything else - file I/O, HTTP,
 * queue, validation, constraint violations - is rethrown immediately.
 *
 * A unit must be one complete, idempotent database write. The helper does not
 * open or roll back transactions itself: wrap the whole unit in
 * DB::transaction(...) (with the default single attempt) so every retry starts
 * from a clean transaction boundary.
 */
final class SqliteRetry
{
    /**
     * Total attempts (initial call plus retries), hard-capped by policy.
     */
    public const MAX_ATTEMPTS = 3;

    public const BACKOFF_MIN_MS = 10;

    public const BACKOFF_MAX_MS = 50;

    /**
     * SQLITE_BUSY. Extended result codes share the low byte.
     */
    private const SQLITE_BUSY = 5;

    private const BUSY_MESSAGE_PATTERN = '/\b(?:SQLITE_BUSY|database(?: (?:file|table|schema))? is (?:locked|busy))\b/i';

    private function __construct() {}

    /**
     * Run an idempotent write unit with a bounded SQLite-busy retry.
     *
     * @template T
     *
     * @param  Closure(): T  $unit
     * @param  int  $maxAttempts  Total attempts, 1..3 (default 3).
     * @param  (Closure(Throwable, int, int, array<string, mixed>): void)|null  $onRetry  Optional retry hook for logging (exception, failed attempt, delay ms, context).
     * @param  array<string, mixed>  $context  Opaque caller context passed to $onRetry.
     * @return T
     *
     * @throws Throwable The last busy exception after the final attempt, or any non-busy exception untouched.
     */
    public static function run(
        Closure $unit,
        int $maxAttempts = self::MAX_ATTEMPTS,
        ?Closure $onRetry = null,
        array $context = [],
    ): mixed {
        if ($maxAttempts < 1 || $maxAttempts > self::MAX_ATTEMPTS) {
            throw new InvalidArgumentException(sprintf(
                'SqliteRetry supports 1 to %d attempts, %d given.',
                self::MAX_ATTEMPTS,
                $maxAttempts,
            ));
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $unit();
            } catch (Throwable $e) {
                if (! self::isBusy($e)) {
                    throw $e;
                }

                if ($attempt >= $maxAttempts) {
                    throw $e;
                }

                $delayMs = self::backoffMilliseconds($attempt);

                if ($onRetry !== null) {
                    $onRetry($e, $attempt, $delayMs, $context);
                }

                usleep($delayMs * 1000);
            }
        }
    }

    /**
     * Determine whether a throwable represents SQLite lock contention.
     */
    public static function isBusy(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException) {
                $driverCode = $current->errorInfo[1] ?? null;

                // Mask extended result codes (e.g. SQLITE_BUSY_SNAPSHOT 517).
                if (is_numeric($driverCode) && (((int) $driverCode) & 0xFF) === self::SQLITE_BUSY) {
                    return true;
                }
            }

            if (preg_match(self::BUSY_MESSAGE_PATTERN, $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delay before the next attempt: 10, 20, 40 ms (capped at 50 ms).
     */
    public static function backoffMilliseconds(int $failedAttempt): int
    {
        $exponent = max(0, $failedAttempt - 1);

        return min(self::BACKOFF_MAX_MS, self::BACKOFF_MIN_MS * (2 ** $exponent));
    }
}
