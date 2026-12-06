<?php

namespace Tests\Unit\Support;

use App\Support\DbDialect;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DbDialectTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        DB::clearResolvedInstance('db');

        parent::tearDown();
    }

    public function test_sqlite_family_returns_identical_sql_for_supported_operations(): void
    {
        foreach (['libsql', 'turso'] as $driver) {
            $this->assertSame(
                DbDialect::date('created_at', 'sqlite'),
                DbDialect::date('created_at', $driver),
                "date() berbeda untuk driver [{$driver}]",
            );
            $this->assertSame(
                DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', 'sqlite'),
                DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', $driver),
                "dateFormat() berbeda untuk driver [{$driver}]",
            );
            $this->assertSame(
                DbDialect::jsonCast('?', 'sqlite'),
                DbDialect::jsonCast('?', $driver),
                "jsonCast() berbeda untuk driver [{$driver}]",
            );
            $this->assertSame(
                DbDialect::integerCast('SUBSTR(order_code, 16)', 'sqlite'),
                DbDialect::integerCast('SUBSTR(order_code, 16)', $driver),
                "integerCast() berbeda untuk driver [{$driver}]",
            );
        }

        $this->assertSame('DATE(created_at)', DbDialect::date('created_at', 'sqlite'));
        $this->assertSame('?', DbDialect::jsonCast('?', 'libsql'));
        $this->assertSame('CAST(SUBSTR(order_code, 16) AS INTEGER)', DbDialect::integerCast('SUBSTR(order_code, 16)', 'turso'));
    }

    public function test_date_format_uses_explicit_sqlite_specifiers(): void
    {
        $this->assertSame(
            "strftime('%Y-%m-%d', created_at)",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD', 'sqlite'),
        );
        $this->assertSame(
            "strftime('%Y-%m', created_at)",
            DbDialect::dateFormat('created_at', 'YYYY-MM', 'libsql'),
        );
        $this->assertSame(
            "strftime('%Y-%m-%d %H:%M:%S', created_at)",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', 'turso'),
        );
    }

    public function test_minutes_and_numeric_month_use_distinct_specifiers(): void
    {
        $minutes = DbDialect::dateFormat('created_at', 'MI', 'sqlite');
        $month = DbDialect::dateFormat('created_at', 'MM', 'libsql');

        $this->assertSame("strftime('%M', created_at)", $minutes);
        $this->assertSame("strftime('%m', created_at)", $month);
        $this->assertNotSame($minutes, $month);
    }

    public function test_month_name_tokens_are_rejected_instead_of_being_formatted_as_minutes(): void
    {
        foreach (['MON', 'MONTH'] as $token) {
            try {
                DbDialect::dateFormat('created_at', $token, 'turso');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($token, $exception->getMessage());

                continue;
            }

            $this->fail("Token [{$token}] tidak ditolak.");
        }
    }

    public function test_generated_format_executes_correctly_on_sqlite(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        $date = $pdo->prepare('SELECT '.DbDialect::date('?', 'sqlite'));
        $date->execute(['2026-12-07 23:30:00']);
        $this->assertSame('2026-12-07', $date->fetchColumn());

        $dateTime = $pdo->prepare('SELECT '.DbDialect::dateFormat('?', 'YYYY-MM-DD HH24:MI:SS', 'turso'));
        $dateTime->execute(['2026-12-07 23:30:00']);
        $this->assertSame('2026-12-07 23:30:00', $dateTime->fetchColumn());
    }

    public function test_like_insensitive_is_shared_by_all_drivers(): void
    {
        $this->assertSame('LOWER(email) LIKE LOWER(?)', DbDialect::likeInsensitive('email'));
    }

    public function test_unknown_driver_throws_with_driver_name_for_every_helper(): void
    {
        foreach (['mysql', 'mariadb', 'tidb', 'pgsql', 'postgres', 'sqlsrv', ''] as $driver) {
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::date('created_at', $driver),
                'date',
            );
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::dateFormat('created_at', 'YYYY-MM-DD', $driver),
                'dateFormat',
            );
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::jsonCast('?', $driver),
                'jsonCast',
            );
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::integerCast('1', $driver),
                'integerCast',
            );
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::disableForeignKeys($driver),
                'disableForeignKeys',
            );
            $this->assertThrowsUnsupportedDriver(
                $driver,
                fn () => DbDialect::enableForeignKeys($driver),
                'enableForeignKeys',
            );
        }
    }

    public function test_foreign_key_helpers_emit_sqlite_pragma_only(): void
    {
        $statements = [];
        DB::shouldReceive('statement')
            ->twice()
            ->andReturnUsing(function (string $sql) use (&$statements): void {
                $statements[] = $sql;
            });

        DbDialect::disableForeignKeys('sqlite');
        DbDialect::enableForeignKeys('libsql');

        $this->assertSame(
            ['PRAGMA foreign_keys = OFF', 'PRAGMA foreign_keys = ON'],
            $statements,
        );
    }

    public function test_generated_sql_contains_no_mysql_only_fragments(): void
    {
        $statements = [];
        DB::shouldReceive('statement')
            ->twice()
            ->andReturnUsing(function (string $sql) use (&$statements): void {
                $statements[] = $sql;
            });

        $sql = [
            DbDialect::date('created_at', 'sqlite'),
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', 'libsql'),
            DbDialect::jsonCast('?', 'turso'),
            DbDialect::integerCast('SUBSTR(order_code, 16)', 'sqlite'),
        ];

        DbDialect::disableForeignKeys('sqlite');
        DbDialect::enableForeignKeys('turso');

        $sql = [...$sql, ...$statements];

        foreach (['DATE_FORMAT', 'FOREIGN_KEY_CHECKS', 'YEAR(', 'MONTH('] as $fragment) {
            foreach ($sql as $statement) {
                $this->assertStringNotContainsString($fragment, $statement);
            }
        }
    }

    public function test_is_sqlite_includes_libsql_and_turso_only(): void
    {
        $this->assertTrue(DbDialect::isSqlite('sqlite'));
        $this->assertTrue(DbDialect::isSqlite('libsql'));
        $this->assertTrue(DbDialect::isSqlite('turso'));
        $this->assertTrue(DbDialect::isSqlite('SQLite'));
        $this->assertFalse(DbDialect::isSqlite('mysql'));
        $this->assertFalse(DbDialect::isSqlite('pgsql'));
    }

    private function assertThrowsUnsupportedDriver(string $driver, callable $call, string $helper): void
    {
        try {
            $call();
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                "[{$driver}]",
                $exception->getMessage(),
                "{$helper}() tidak menyebut driver [{$driver}] pada pesan exception.",
            );

            return;
        }

        $this->fail("{$helper}() menerima driver tidak didukung [{$driver}].");
    }
}
