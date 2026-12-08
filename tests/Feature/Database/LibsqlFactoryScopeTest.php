<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\SQLiteConnection;
use Libsql\Laravel\Database\LibsqlConnectionFactory;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Guard against the libSQL package hijacking every database connection.
 *
 * LibsqlServiceProvider binds its LibsqlConnectionFactory as the global
 * "db.factory". Without a driver check inside the factory, every connection
 * (sqlite, mysql, ...) is built as a LibsqlConnection and reports its driver
 * as "libsql". These tests pin the seam: a sqlite config routed through the
 * bound factory must still be a Laravel SQLiteConnection with a working
 * SQLiteConnector, while the package's libsql resolver stays registered.
 */
final class LibsqlFactoryScopeTest extends TestCase
{
    public function test_bound_factory_builds_sqlite_connections_with_laravels_class_and_connector(): void
    {
        $factory = $this->app->make('db.factory');

        self::assertInstanceOf(LibsqlConnectionFactory::class, $factory, 'The vendored service provider should still bind its factory.');

        $connection = $factory->make([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        self::assertInstanceOf(SQLiteConnection::class, $connection);
        self::assertSame('sqlite', $connection->getDriverName());

        // Force the lazy PDO resolver so createConnector() is exercised too:
        // without the delegation it returns null and this query fails.
        self::assertSame(1, $connection->selectOne('select 1 as ok')->ok);
    }

    public function test_sqlite_app_connection_is_not_reported_as_libsql(): void
    {
        $connection = $this->app['db']->connection('sqlite');

        self::assertInstanceOf(SQLiteConnection::class, $connection);
        self::assertSame('sqlite', $connection->getDriverName());
    }

    public function test_libsql_connection_resolver_is_still_registered(): void
    {
        $manager = $this->app['db'];
        $extensions = (new ReflectionProperty($manager, 'extensions'))->getValue($manager);

        self::assertArrayHasKey('libsql', $extensions, 'The package must keep registering the libsql connection extension.');
        self::assertIsCallable($extensions['libsql']);
    }
}
