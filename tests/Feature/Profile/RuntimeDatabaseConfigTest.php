<?php

namespace Tests\Feature\Profile;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RuntimeDatabaseConfigTest extends TestCase
{
    public function test_runtime_database_connections_only_contain_supported_sqlite_family(): void
    {
        $connections = array_keys(config('database.connections', []));

        $this->assertContains('sqlite', $connections);
        $this->assertContains('libsql', $connections);
        $this->assertArrayNotHasKey('redis', config('database'));

        foreach (['mysql', 'mariadb', 'pgsql', 'sqlsrv'] as $unsupported) {
            $this->assertNotContains(
                $unsupported,
                $connections,
                "The [{$unsupported}] connection must not be merged into the runtime config.",
            );
        }
    }

    public function test_default_database_connection_is_sqlite(): void
    {
        $this->assertSame('sqlite', config('database.default'));
    }

    public function test_application_boots_and_can_query_the_default_database(): void
    {
        $this->assertTrue($this->app->hasBeenBootstrapped());
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        $rows = DB::select('select 1 as ok');

        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]->ok);
    }
}
