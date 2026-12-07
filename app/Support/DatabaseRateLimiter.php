<?php

namespace App\Support;

use App\Support\Database\SqliteRetry;
use Closure;
use Illuminate\Cache\RateLimiter as BaseRateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Rate limiter durabel berbasis tabel `rate_limits` (P2-04).
 *
 * Laravel `RateLimiter` bawaan menyimpan hitungan di cache. Pada profil Vercel
 * cache default adalah array per-request sehingga limit login/reset selalu
 * hilang. Kelas ini mengganti seluruh jalur penyimpanan cache dengan tabel
 * `rate_limits`, memakai transaksi dan unique index `(key, scope)` sebagai
 * backstop konkurensi.
 *
 * Semantik mengikuti `Illuminate\Cache\RateLimiter`:
 * - `increment()`/`hit()` menaikkan `attempts`; `expires_at` tidak bergeser
 *   selama jendela aktif (fixed window, sama seperti cache `add` + `increment`).
 * - Baris kedaluwarsa di-reset secara lazy dan dapat dibersihkan massal lewat
 *   `cleanupExpired()`.
 * - `scope` memisahkan kelompok limit pada tabel yang sama (default
 *   `default`, sesuai default kolom P2-04).
 *
 * Cache repository tetap diteruskan ke parent karena kontrak konstruktor
 * framework, tetapi tidak pernah dibaca atau ditulis oleh kelas ini. Jalur
 * throttle middleware (`ThrottleRequests`) tetap menerima instance ini karena
 * kelas mewarisi `Illuminate\Cache\RateLimiter`.
 */
final class DatabaseRateLimiter extends BaseRateLimiter
{
    /**
     * Total percobaan tulis saat unique index `(key, scope)` menolak insert
     * karena balapan antar koneksi.
     */
    public const MAX_WRITE_ATTEMPTS = 5;

    /**
     * Panjang kolom `key` pada tabel `rate_limits`.
     */
    private const MAX_KEY_LENGTH = 255;

    /**
     * Panjang kolom `scope` pada tabel `rate_limits`.
     */
    private const MAX_SCOPE_LENGTH = 64;

    private readonly Closure $connectionResolver;

    private readonly string $table;

    private readonly string $scope;

    private ?ConnectionInterface $resolvedConnection = null;

    /**
     * @param  ConnectionInterface|Closure(): ConnectionInterface  $connection
     */
    public function __construct(
        Cache $cache,
        ConnectionInterface|Closure $connection,
        string $table = 'rate_limits',
        string $scope = 'default',
    ) {
        parent::__construct($cache);

        if ($table === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid rate limit table [{$table}].");
        }

        if ($scope === '' || strlen($scope) > self::MAX_SCOPE_LENGTH) {
            throw new InvalidArgumentException(
                'Rate limit scope must be 1-'.self::MAX_SCOPE_LENGTH.' characters.'
            );
        }

        // Koneksi di-resolve lazily: route:list dan boot Filament bisa
        // me-resolve RateLimiter tanpa pernah menjalankan throttle, jadi
        // binding tidak boleh membuka koneksi DB (mis. libsql Vercel) lebih
        // awal dari kebutuhan.
        $this->connectionResolver = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
        $this->table = $table;
        $this->scope = $scope;
    }

    /**
     * Increment (or decrement) the counter for a key and decay window.
     *
     * The whole read-modify-write unit runs in a transaction. The first
     * statement is a conditional UPDATE, which acquires the SQLite write lock
     * under the configured `BEGIN IMMEDIATE` mode; unchanged/missing rows then
     * fall through to an expiring reset or insert. If two connections still
     * race on the insert, the unique `(key, scope)` index raises a unique
     * violation and the transaction is retried from scratch.
     *
     * @param  string  $key
     * @param  \DateTimeInterface|\DateInterval|int  $decaySeconds
     * @param  int  $amount
     * @return int
     */
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->normalizeKey($key);
        $amount = (int) $amount;

        return $this->withUniqueRetry(function () use ($key, $decaySeconds, $amount): int {
            $connection = $this->connection();

            return $connection->transaction(function () use ($connection, $key, $decaySeconds, $amount): int {
                $now = Carbon::now();
                $expiresAt = $now->copy()->addSeconds($this->secondsUntil($decaySeconds));

                $expression = $amount >= 0
                    ? 'attempts + '.$amount
                    : 'CASE WHEN attempts + ('.$amount.') < 0 THEN 0 ELSE attempts + ('.$amount.') END';

                $updated = $this->query()
                    ->where('key', $key)
                    ->where('scope', $this->scope)
                    ->where('expires_at', '>', $now)
                    ->update([
                        'attempts' => $connection->raw($expression),
                        'updated_at' => $now,
                    ]);

                if ($updated > 0) {
                    return (int) $this->query()
                        ->where('key', $key)
                        ->where('scope', $this->scope)
                        ->value('attempts');
                }

                // The row exists but its window has expired: start a fresh
                // window instead of merging old attempts into the new one.
                $reset = $this->query()
                    ->where('key', $key)
                    ->where('scope', $this->scope)
                    ->where('expires_at', '<=', $now)
                    ->update([
                        'attempts' => max(0, $amount),
                        'expires_at' => $expiresAt,
                        'updated_at' => $now,
                    ]);

                if ($reset > 0) {
                    return max(0, $amount);
                }

                // No row yet. The unique index turns a concurrent insert into
                // a UniqueConstraintViolationException handled by the retry.
                $this->query()->insert([
                    'key' => $key,
                    'scope' => $this->scope,
                    'attempts' => max(0, $amount),
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return max(0, $amount);
            }, 1);
        });
    }

    /**
     * Determine if the key has exceeded the maximum number of attempts in its
     * current window. Expired rows are removed lazily.
     *
     * @param  string  $key
     * @param  int  $maxAttempts
     * @return bool
     */
    public function tooManyAttempts($key, $maxAttempts)
    {
        $key = $this->normalizeKey($key);
        $row = $this->row($key);

        if ($row === null) {
            return false;
        }

        if ($this->isExpired($row)) {
            $this->resetAttempts($key);

            return false;
        }

        return (int) $row->attempts >= (int) $maxAttempts;
    }

    /**
     * Get the number of attempts for the given key. Expired counters read as
     * zero and the stale row is removed.
     *
     * @param  string  $key
     * @return int
     */
    public function attempts($key)
    {
        $key = $this->normalizeKey($key);
        $row = $this->row($key);

        if ($row === null) {
            return 0;
        }

        if ($this->isExpired($row)) {
            $this->resetAttempts($key);

            return 0;
        }

        return (int) $row->attempts;
    }

    /**
     * Reset the attempts for the given key.
     *
     * @param  string  $key
     * @return bool
     */
    public function resetAttempts($key)
    {
        return $this->query()
            ->where('key', $this->normalizeKey($key))
            ->where('scope', $this->scope)
            ->delete() > 0;
    }

    /**
     * Clear the hits and lockout window for the given key.
     *
     * @param  string  $key
     * @return void
     */
    public function clear($key)
    {
        $this->resetAttempts($key);
    }

    /**
     * Get the number of seconds until the key is accessible again.
     *
     * @param  string  $key
     * @return int
     */
    public function availableIn($key)
    {
        $row = $this->row($this->normalizeKey($key));

        if ($row === null || $this->isExpired($row)) {
            return 0;
        }

        $remaining = Carbon::parse($row->expires_at)->getTimestamp() - Carbon::now()->getTimestamp();

        return max(0, (int) ceil($remaining));
    }

    /**
     * Delete every expired counter in the table. Intended for the periodic
     * `ops:prune` path; normal reads/writes already reset their own stale row.
     */
    public function cleanupExpired(): int
    {
        return $this->query()
            ->where('expires_at', '<=', Carbon::now())
            ->delete();
    }

    /**
     * @return Builder
     */
    private function query()
    {
        return $this->connection()->table($this->table);
    }

    private function connection(): ConnectionInterface
    {
        return $this->resolvedConnection ??= ($this->connectionResolver)();
    }

    /**
     * @return object|null
     */
    private function row(string $key)
    {
        return $this->query()
            ->where('key', $key)
            ->where('scope', $this->scope)
            ->first();
    }

    private function isExpired(object $row): bool
    {
        return Carbon::parse($row->expires_at)->lessThanOrEqualTo(Carbon::now());
    }

    /**
     * Keep the stored key within the schema width. Normal auth keys are far
     * below the limit; overlong values are hashed instead of failing at the
     * database boundary.
     */
    private function normalizeKey(mixed $key): string
    {
        $key = $this->cleanRateLimiterKey((string) $key);

        return strlen($key) > self::MAX_KEY_LENGTH
            ? hash('sha256', $key)
            : $key;
    }

    /**
     * Run the transactional unit, retrying only unique violations caused by a
     * concurrent insert of the same `(key, scope)` row. SQLite busy retries are
     * delegated to the shared SqliteRetry helper.
     *
     * @template T
     *
     * @param  Closure(): T  $unit
     * @return T
     */
    private function withUniqueRetry(Closure $unit): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return SqliteRetry::run($unit);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::MAX_WRITE_ATTEMPTS) {
                    throw $e;
                }

                usleep(1_000 * $attempt);
            }
        }
    }
}
