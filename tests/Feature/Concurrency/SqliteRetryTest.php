<?php

namespace Tests\Feature\Concurrency;

use App\Support\Database\SqliteRetry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class SqliteRetryTest extends TestCase
{
    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $path = tempnam(sys_get_temp_dir(), 'minepos-sqlite-retry-');
        $this->assertNotFalse($path);
        $this->databasePath = $path;

        config([
            'database.connections.sqlite_retry_a' => $this->sqliteConfig(),
            'database.connections.sqlite_retry_b' => $this->sqliteConfig(),
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite_retry_a');
        DB::purge('sqlite_retry_b');

        if (isset($this->databasePath)) {
            foreach ([$this->databasePath, $this->databasePath.'-wal', $this->databasePath.'-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function sqliteConfig(): array
    {
        return [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            // Keep the test fast: the helper, not the driver, owns the wait.
            'busy_timeout' => 0,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ];
    }

    private function busyException(): QueryException
    {
        $previous = new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
        $previous->errorInfo = ['HY000', 5, 'database is locked'];

        return new QueryException(
            'sqlite',
            'insert into "retry_items" ("name") values (?)',
            ['locked'],
            $previous,
        );
    }

    public function test_busy_exception_is_retried_then_succeeds(): void
    {
        $attempts = 0;

        $result = SqliteRetry::run(function () use (&$attempts): string {
            $attempts++;

            if ($attempts < 3) {
                throw $this->busyException();
            }

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(3, $attempts);
    }

    public function test_retry_hook_receives_attempts_delays_and_context(): void
    {
        $attempts = 0;
        $events = [];
        $context = ['operation' => 'place-order', 'order_id' => 42];

        $result = SqliteRetry::run(
            unit: function () use (&$attempts): string {
                $attempts++;

                if ($attempts < 3) {
                    throw $this->busyException();
                }

                return 'ok';
            },
            maxAttempts: 3,
            onRetry: function (Throwable $e, int $attempt, int $delayMs, array $context) use (&$events): void {
                $this->assertTrue(SqliteRetry::isBusy($e));

                $events[] = [$attempt, $delayMs, $context];
            },
            context: $context,
        );

        $this->assertSame('ok', $result);
        $this->assertSame([
            [1, 10, $context],
            [2, 20, $context],
        ], $events);
    }

    public function test_non_busy_exception_is_rethrown_without_retry(): void
    {
        $attempts = 0;
        $failure = new RuntimeException('cURL error 28: Operation timed out');

        try {
            SqliteRetry::run(function () use (&$attempts, $failure): never {
                $attempts++;

                throw $failure;
            });
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertSame(1, $attempts);
    }

    public function test_unique_constraint_violation_is_not_retried(): void
    {
        $attempts = 0;

        $unique = new QueryException(
            'sqlite',
            'insert into "users" ("email") values (?)',
            ['taken@example.test'],
            new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email'),
        );

        try {
            SqliteRetry::run(function () use (&$attempts, $unique): never {
                $attempts++;

                throw $unique;
            });
        } catch (QueryException $e) {
            $this->assertSame($unique, $e);
        }

        $this->assertSame(1, $attempts);
    }

    public function test_max_attempts_are_respected_and_pause_between_retries(): void
    {
        $attempts = 0;
        $busy = $this->busyException();
        $startedAt = hrtime(true);

        try {
            SqliteRetry::run(function () use (&$attempts, $busy): never {
                $attempts++;

                throw $busy;
            });
        } catch (QueryException $e) {
            $this->assertSame($busy, $e);
        }

        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        $this->assertSame(3, $attempts);
        // Two backoffs: 10 ms + 20 ms.
        $this->assertGreaterThanOrEqual(25, $elapsedMs);
        $this->assertLessThan(1000, $elapsedMs);
    }

    public function test_attempt_count_is_bounded_to_three(): void
    {
        foreach ([0, 4] as $invalidAttempts) {
            try {
                SqliteRetry::run(fn (): string => 'never', maxAttempts: $invalidAttempts);
                $this->fail("maxAttempts={$invalidAttempts} should be rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('1 to 3 attempts', $e->getMessage());
            }
        }
    }

    public function test_backoff_is_monotonic_and_within_ten_to_fifty_milliseconds(): void
    {
        $delays = array_map(
            static fn (int $attempt): int => SqliteRetry::backoffMilliseconds($attempt),
            [1, 2, 3, 4, 5],
        );

        $this->assertSame([10, 20, 40, 50, 50], $delays);

        foreach ($delays as $delay) {
            $this->assertGreaterThanOrEqual(10, $delay);
            $this->assertLessThanOrEqual(50, $delay);
        }
    }

    public function test_busy_detection_accepts_sqlite_codes_and_messages_only(): void
    {
        $withCode = new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
        $withCode->errorInfo = ['HY000', 5, 'database is locked'];
        $this->assertTrue(SqliteRetry::isBusy($withCode));

        $extendedCode = new PDOException('SQLSTATE[HY000]: General error: 517 database is locked');
        $extendedCode->errorInfo = ['HY000', 517, 'database is locked'];
        $this->assertTrue(SqliteRetry::isBusy($extendedCode));

        $this->assertTrue(SqliteRetry::isBusy(new RuntimeException('database is busy')));
        $this->assertTrue(SqliteRetry::isBusy(new RuntimeException('database table is locked: retry_items')));

        $this->assertFalse(SqliteRetry::isBusy(new RuntimeException('database disk image is malformed')));
        $this->assertFalse(SqliteRetry::isBusy(new RuntimeException('SQLSTATE[HY000]: General error: 11 database disk image is malformed')));
    }

    public function test_real_sqlite_file_busy_is_retried_after_lock_release(): void
    {
        $holder = DB::connection('sqlite_retry_a');
        $worker = DB::connection('sqlite_retry_b');

        $holder->statement('create table retry_items (id integer primary key autoincrement, name text not null)');
        $holder->beginTransaction();
        $holder->table('retry_items')->insert(['name' => 'holder']);

        $attempts = 0;
        $retryDelays = [];

        try {
            $result = SqliteRetry::run(
                unit: function () use ($worker, &$attempts): string {
                    $attempts++;

                    return $worker->transaction(function () use ($worker): string {
                        $worker->table('retry_items')->insert(['name' => 'worker']);

                        return 'committed';
                    });
                },
                maxAttempts: 3,
                onRetry: function (Throwable $e, int $attempt, int $delayMs) use ($holder, $worker, &$retryDelays): void {
                    $this->assertTrue(SqliteRetry::isBusy($e));
                    $this->assertSame(0, $worker->transactionLevel());
                    $retryDelays[] = $delayMs;

                    // Release the write lock exactly between attempts.
                    $holder->rollBack();
                },
            );

            $this->assertSame('committed', $result);
            $this->assertSame(2, $attempts);
            $this->assertSame([10], $retryDelays);
            $this->assertSame(0, $worker->transactionLevel());
            $this->assertSame(1, $worker->table('retry_items')->count());
            $this->assertSame('worker', $worker->table('retry_items')->value('name'));
        } finally {
            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
        }
    }

    public function test_real_sqlite_file_busy_exhausts_attempts_without_partial_writes(): void
    {
        $holder = DB::connection('sqlite_retry_a');
        $worker = DB::connection('sqlite_retry_b');

        $holder->statement('create table retry_items (id integer primary key autoincrement, name text not null)');
        $holder->beginTransaction();
        $holder->table('retry_items')->insert(['name' => 'holder']);

        $attempts = 0;

        try {
            SqliteRetry::run(
                unit: function () use ($worker, &$attempts): void {
                    $attempts++;

                    $worker->transaction(function () use ($worker): void {
                        $worker->table('retry_items')->insert(['name' => 'worker']);
                    });
                },
                maxAttempts: 2,
            );

            $this->fail('The worker transaction should not acquire the write lock.');
        } catch (Throwable $e) {
            $this->assertTrue(SqliteRetry::isBusy($e));
        } finally {
            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
        }

        $this->assertSame(2, $attempts);
        $this->assertSame(0, $worker->transactionLevel());
        $this->assertSame(0, $worker->table('retry_items')->count());
    }

    public function test_transaction_is_rolled_back_before_a_busy_unit_is_retried(): void
    {
        $db = DB::connection('sqlite_retry_a');
        $db->statement('create table retry_items (id integer primary key autoincrement, name text not null)');

        $attempts = 0;

        $result = SqliteRetry::run(function () use ($db, &$attempts): string {
            $attempts++;

            return $db->transaction(function () use ($db, $attempts): string {
                $db->table('retry_items')->insert(['name' => 'attempt-'.$attempts]);

                if ($attempts === 1) {
                    throw $this->busyException();
                }

                return 'committed';
            });
        });

        $this->assertSame('committed', $result);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $db->table('retry_items')->count());
        $this->assertSame('attempt-2', $db->table('retry_items')->value('name'));
    }

    public function test_transaction_is_rolled_back_when_unit_throws_non_busy(): void
    {
        $db = DB::connection('sqlite_retry_a');
        $db->statement('create table retry_items (id integer primary key autoincrement, name text not null)');

        $attempts = 0;

        try {
            SqliteRetry::run(function () use ($db, &$attempts): void {
                $attempts++;

                $db->transaction(function () use ($db): void {
                    $db->table('retry_items')->insert(['name' => 'rolled-back']);

                    throw new RuntimeException('validation failed');
                });
            });

            $this->fail('The non-busy exception should escape.');
        } catch (RuntimeException $e) {
            $this->assertSame('validation failed', $e->getMessage());
        }

        $this->assertSame(1, $attempts);
        $this->assertSame(0, $db->table('retry_items')->count());
    }
}
