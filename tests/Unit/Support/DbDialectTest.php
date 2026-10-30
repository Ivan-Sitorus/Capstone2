<?php

namespace Tests\Unit\Support;

use App\Support\DbDialect;
use PHPUnit\Framework\TestCase;

class DbDialectTest extends TestCase
{
    public function test_date_uses_native_syntax_per_driver(): void
    {
        $this->assertSame('(created_at)::date', DbDialect::date('created_at', 'pgsql'));
        $this->assertSame('DATE(created_at)', DbDialect::date('created_at', 'mysql'));
        $this->assertSame('DATE(created_at)', DbDialect::date('created_at', 'sqlite'));
    }

    public function test_date_format_translates_portable_tokens(): void
    {
        $this->assertSame(
            "to_char(created_at, 'YYYY-MM-DD')",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD', 'pgsql'),
        );
        $this->assertSame(
            "DATE_FORMAT(created_at, '%Y-%m-%d')",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD', 'mysql'),
        );
        $this->assertSame(
            "strftime('%Y-%m-%d', created_at)",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD', 'sqlite'),
        );
    }

    public function test_date_format_translates_time_tokens(): void
    {
        $this->assertSame(
            "DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%S')",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', 'mysql'),
        );
        $this->assertSame(
            "strftime('%Y-%m-%d %H:%M:%S', created_at)",
            DbDialect::dateFormat('created_at', 'YYYY-MM-DD HH24:MI:SS', 'sqlite'),
        );
    }

    public function test_like_insensitive_is_shared_by_all_drivers(): void
    {
        $this->assertSame('LOWER(email) LIKE LOWER(?)', DbDialect::likeInsensitive('email'));
    }

    public function test_json_cast_is_portable(): void
    {
        $this->assertSame('?::json', DbDialect::jsonCast('?', 'pgsql'));
        $this->assertSame('CAST(? AS JSON)', DbDialect::jsonCast('?', 'mysql'));
        $this->assertSame('?', DbDialect::jsonCast('?', 'sqlite'));
    }

    public function test_integer_cast_uses_signed_on_mysql(): void
    {
        $this->assertSame('CAST(SUBSTR(order_code, 16) AS SIGNED)', DbDialect::integerCast('SUBSTR(order_code, 16)', 'mysql'));
        $this->assertSame('CAST(SUBSTR(order_code, 16) AS INTEGER)', DbDialect::integerCast('SUBSTR(order_code, 16)', 'pgsql'));
        $this->assertSame('CAST(SUBSTR(order_code, 16) AS INTEGER)', DbDialect::integerCast('SUBSTR(order_code, 16)', 'sqlite'));
    }

    public function test_driver_groups_include_aliases(): void
    {
        $this->assertTrue(DbDialect::isPostgres('postgresql'));
        $this->assertTrue(DbDialect::isMysql('tidb'));
        $this->assertTrue(DbDialect::isMysql('mariadb'));
        $this->assertTrue(DbDialect::isSqlite('sqlite'));
        $this->assertFalse(DbDialect::isSqlite('mysql'));
    }
}
