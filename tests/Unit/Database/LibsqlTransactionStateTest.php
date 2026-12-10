<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Libsql\Connection;
use Libsql\Laravel\Database\LibsqlDatabase;
use Libsql\LibsqlException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Transaction-state recovery for the vendored libSQL adapter.
 *
 * The remote driver runs BEGIN/COMMIT/ROLLBACK as SQL on one Hrana stream.
 * Transient WAN failures can make COMMIT or ROLLBACK throw while the server has
 * already ended (or lost) the transaction. The adapter's local flag must not
 * stay true in that case, otherwise every later beginTransaction() fails with
 * "Already in a transaction" even though the server has no transaction.
 *
 * These tests drive a scripted Libsql\Connection so they need no FFI, no
 * network, and no database file; they only exercise LibsqlDatabase state.
 */
final class LibsqlTransactionStateTest extends TestCase
{
    public function test_commit_failure_clears_the_flag_and_surfaces_the_original_exception(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect(
            'COMMIT',
            new LibsqlException('Hrana: api error: status=404 Not Found, body={"error":"stream not found: abc"}', 404),
        );

        $database = $this->databaseWith($connection);

        self::assertTrue($database->beginTransaction());
        self::assertTrue($database->inTransaction());

        try {
            $database->commit();
            self::fail('A failed COMMIT must be rethrown.');
        } catch (LibsqlException $e) {
            self::assertSame(404, $e->getCode(), 'The original exception code must survive the flag reset.');
            self::assertStringContainsString('stream not found', $e->getMessage());
        }

        self::assertFalse($database->inTransaction(), 'A failed COMMIT must clear the local transaction flag.');

        // The connection must be immediately reusable: a clean BEGIN + COMMIT
        // on the same adapter has to work without "Already in a transaction".
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect('COMMIT');

        self::assertTrue($database->beginTransaction());
        self::assertTrue($database->commit());
        self::assertFalse($database->inTransaction());

        self::assertSame(['BEGIN IMMEDIATE', 'COMMIT', 'BEGIN IMMEDIATE', 'COMMIT'], $connection->executed);
    }

    public function test_rollback_failure_clears_the_flag_and_surfaces_the_original_exception(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect(
            'ROLLBACK',
            new LibsqlException('Hrana: http error: connection closed before message completed', 502),
        );

        $database = $this->databaseWith($connection);

        self::assertTrue($database->beginTransaction());

        try {
            $database->rollBack();
            self::fail('A failed ROLLBACK must be rethrown.');
        } catch (LibsqlException $e) {
            self::assertSame(502, $e->getCode());
            self::assertStringContainsString('connection closed', $e->getMessage());
        }

        self::assertFalse($database->inTransaction(), 'A failed ROLLBACK must clear the local transaction flag.');

        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect('ROLLBACK');

        self::assertTrue($database->beginTransaction());
        self::assertTrue($database->rollBack());
        self::assertFalse($database->inTransaction());
    }

    /**
     * A BEGIN rejected by the server as a transaction-state mismatch must end
     * the stale server transaction with ROLLBACK before the single BEGIN
     * retry. The three messages below are the ones the adapter treats as a
     * stale/incoherent transaction state.
     *
     * The scripted connection pins the order: if the adapter retries BEGIN
     * without a ROLLBACK first, the fake rejects the unexpected call and the
     * test fails.
     *
     * @param  non-empty-string  $message
     */
    #[DataProvider('transactionStateMismatchProvider')]
    public function test_begin_rolls_back_the_stale_server_transaction_before_retrying_once(string $message): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE', new LibsqlException($message, 409));
        $connection->expect('ROLLBACK');
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect('COMMIT');

        $database = $this->databaseWith($connection);
        $this->forceTransactionFlag($database, true);

        self::assertTrue($database->beginTransaction(), 'The single BEGIN retry should succeed.');
        self::assertTrue($database->inTransaction());
        self::assertTrue($database->commit());
        self::assertFalse($database->inTransaction());

        self::assertSame(
            ['BEGIN IMMEDIATE', 'ROLLBACK', 'BEGIN IMMEDIATE', 'COMMIT'],
            $connection->executed,
            'The adapter must end the stale server transaction before retrying BEGIN exactly once.',
        );
    }

    /**
     * ROLLBACK may itself report that the server already ended the
     * transaction. That is the desired end state, so the retry still runs.
     */
    public function test_begin_recovery_ignores_a_rollback_with_no_active_transaction(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect(
            'BEGIN IMMEDIATE',
            new LibsqlException('cannot start a transaction within a transaction', 409),
        );
        $connection->expect(
            'ROLLBACK',
            new LibsqlException('cannot rollback - no transaction is active', 1),
        );
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect('COMMIT');

        $database = $this->databaseWith($connection);
        $this->forceTransactionFlag($database, true);

        self::assertTrue($database->beginTransaction());
        self::assertTrue($database->commit());

        self::assertSame(
            ['BEGIN IMMEDIATE', 'ROLLBACK', 'BEGIN IMMEDIATE', 'COMMIT'],
            $connection->executed,
        );
    }

    /**
     * @return iterable<string, array{0: non-empty-string}>
     */
    public static function transactionStateMismatchProvider(): iterable
    {
        yield 'server says a transaction is still open' => ['cannot start a transaction within a transaction'];
        yield 'lost Hrana stream' => ['Hrana: api error: status=404 Not Found, body={"error":"stream not found: 4309b9a2:325c112"}'];
        yield 'server already ended the transaction' => ['cannot commit - no transaction is active'];
    }

    public function test_begin_recovery_still_retries_when_rollback_cannot_reach_the_lost_stream(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE', new LibsqlException('stream not found: dead', 404));
        $connection->expect('ROLLBACK', new LibsqlException('stream not found: dead', 404));
        $connection->expect('BEGIN IMMEDIATE');
        $connection->expect('COMMIT');

        $database = $this->databaseWith($connection);
        $this->forceTransactionFlag($database, true);

        self::assertTrue($database->beginTransaction());
        self::assertTrue($database->commit());

        self::assertSame(
            ['BEGIN IMMEDIATE', 'ROLLBACK', 'BEGIN IMMEDIATE', 'COMMIT'],
            $connection->executed,
            'The retry must run on a fresh stream even when the old stream cannot be rolled back.',
        );
    }

    public function test_begin_retry_failure_is_surfaced_and_the_flag_stays_clear(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE', new LibsqlException('stream not found: dead', 404));
        $connection->expect('ROLLBACK');
        $connection->expect('BEGIN IMMEDIATE', new LibsqlException('connection reset by peer', 500));

        $database = $this->databaseWith($connection);
        $this->forceTransactionFlag($database, true);

        try {
            $database->beginTransaction();
            self::fail('The second BEGIN failure must be rethrown.');
        } catch (LibsqlException $e) {
            self::assertSame(500, $e->getCode());
        }

        self::assertFalse($database->inTransaction());
        self::assertSame(['BEGIN IMMEDIATE', 'ROLLBACK', 'BEGIN IMMEDIATE'], $connection->executed);
    }

    public function test_unrelated_begin_error_is_not_retried(): void
    {
        $connection = new ScriptedLibsqlConnection;
        $connection->expect('BEGIN IMMEDIATE', new LibsqlException('authorization denied', 401));

        $database = $this->databaseWith($connection);

        try {
            $database->beginTransaction();
            self::fail('An unrelated BEGIN error must surface immediately.');
        } catch (LibsqlException $e) {
            self::assertSame(401, $e->getCode());
        }

        self::assertFalse($database->inTransaction());
        self::assertSame(['BEGIN IMMEDIATE'], $connection->executed);
    }

    private function databaseWith(Connection $connection): LibsqlDatabase
    {
        $database = (new ReflectionClass(LibsqlDatabase::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(LibsqlDatabase::class, 'db'))->setValue($database, $connection);

        return $database;
    }

    private function forceTransactionFlag(LibsqlDatabase $database, bool $value): void
    {
        (new ReflectionProperty(LibsqlDatabase::class, 'in_transaction'))->setValue($database, $value);
    }
}

/**
 * Scripted stand-in for the FFI connection.
 *
 * Each executeBatch() consumes one expected step: the SQL string, plus an
 * optional exception to throw. Any unexpected call fails loudly so the test
 * also pins the exact BEGIN/COMMIT/ROLLBACK sequence.
 */
final class ScriptedLibsqlConnection extends Connection
{
    /** @var list<array{sql: string, error: ?\Throwable}> */
    private array $script = [];

    /** @var list<string> */
    public array $executed = [];

    public function __construct()
    {
        // Intentionally does not call the parent constructor: the parent needs
        // an FFI CData handle, while this test only needs the executeBatch()
        // seam.
    }

    public function __destruct()
    {
        // The parent destructor calls libsql_connection_deinit() on the
        // uninitialised CData; skip it for this fake.
    }

    public function expect(string $sql, ?\Throwable $error = null): void
    {
        $this->script[] = ['sql' => $sql, 'error' => $error];
    }

    public function executeBatch(string $sql): void
    {
        $this->executed[] = $sql;

        $step = array_shift($this->script);
        if ($step === null) {
            throw new \RuntimeException('Unexpected executeBatch() call: '.$sql);
        }
        if ($step['sql'] !== $sql) {
            throw new \RuntimeException("Expected executeBatch('{$step['sql']}'), got '{$sql}'.");
        }
        if ($step['error'] !== null) {
            throw $step['error'];
        }
    }
}
