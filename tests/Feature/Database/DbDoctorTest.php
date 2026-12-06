<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class DbDoctorTest extends TestCase
{
    /** @var list<string> */
    private array $tempDatabases = [];

    /** @var list<string> */
    private array $connectionNames = [];

    protected function tearDown(): void
    {
        foreach ($this->connectionNames as $name) {
            DB::purge($name);
        }

        foreach ($this->tempDatabases as $path) {
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        parent::tearDown();
    }

    public function test_healthy_file_sqlite_exits_zero(): void
    {
        $path = $this->createDatabase([
            'CREATE TABLE parents (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))',
            "INSERT INTO parents (name) VALUES ('induk')",
            'INSERT INTO children (parent_id) VALUES (1)',
        ]);

        $this->configureSqlite('doctor_file', $path);

        $this->artisan('db:doctor', ['--connection' => 'doctor_file'])
            ->expectsOutputToContain('[OK] driver: sqlite')
            ->expectsOutputToContain('[OK] foreign_keys: 1')
            ->expectsOutputToContain('[OK] journal_mode: wal')
            ->expectsOutputToContain('[OK] busy_timeout: 5000 ms')
            ->expectsOutputToContain('[OK] synchronous: NORMAL (1)')
            ->expectsOutputToContain('[OK] integrity_check: ok')
            ->expectsOutputToContain('[OK] foreign_key_check: tidak ada pelanggaran')
            ->expectsOutputToContain('[OK] wal_size:')
            ->expectsOutputToContain('Hasil: SEHAT')
            ->assertExitCode(0);
    }

    public function test_memory_sqlite_is_allowed_with_explicit_skip_message(): void
    {
        $this->configureSqlite('doctor_memory', ':memory:');

        $this->artisan('db:doctor', ['--connection' => 'doctor_memory'])
            ->expectsOutputToContain('[LEWATI] journal_mode: database in-memory')
            ->expectsOutputToContain('[LEWATI] wal_size: WAL hanya berlaku untuk database file SQLite')
            ->expectsOutputToContain('Hasil: SEHAT')
            ->assertExitCode(0);
    }

    public function test_unsupported_driver_fails_with_actionable_message(): void
    {
        $this->connectionNames[] = 'doctor_unsupported';

        config()->set('database.connections.doctor_unsupported', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'minepos',
            'username' => 'postgres',
            'password' => 'postgres',
        ]);

        DB::purge('doctor_unsupported');

        $this->artisan('db:doctor', ['--connection' => 'doctor_unsupported'])
            ->expectsOutputToContain('[GAGAL] driver: driver "pgsql" tidak didukung')
            ->expectsOutputToContain('DB_CONNECTION=sqlite')
            ->expectsOutputToContain('Hasil: TIDAK SEHAT')
            ->assertExitCode(1);
    }

    public function test_disabled_foreign_key_enforcement_fails(): void
    {
        $path = $this->createDatabase([
            'CREATE TABLE parents (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
        ]);

        $this->configureSqlite('doctor_fk_off', $path, foreignKeyConstraints: false);

        $this->artisan('db:doctor', ['--connection' => 'doctor_fk_off'])
            ->expectsOutputToContain('[GAGAL] foreign_keys: 0')
            ->expectsOutputToContain('DB_FOREIGN_KEYS=true')
            ->expectsOutputToContain('Hasil: TIDAK SEHAT')
            ->assertExitCode(1);
    }

    public function test_foreign_key_violation_is_detected_on_a_temp_database(): void
    {
        $path = $this->createDatabase([
            'PRAGMA foreign_keys = OFF',
            'CREATE TABLE parents (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))',
            "INSERT INTO parents (id, name) VALUES (1, 'induk')",
            'INSERT INTO children (parent_id) VALUES (99)',
        ]);

        $this->configureSqlite('doctor_fk_violation', $path);

        $this->artisan('db:doctor', ['--connection' => 'doctor_fk_violation'])
            ->expectsOutputToContain('[GAGAL] foreign_key_check: 1 pelanggaran pada tabel: children')
            ->expectsOutputToContain('PRAGMA foreign_key_check')
            ->expectsOutputToContain('Hasil: TIDAK SEHAT')
            ->assertExitCode(1);
    }

    /**
     * @param  list<string>  $statements
     */
    private function createDatabase(array $statements): string
    {
        $path = tempnam(sys_get_temp_dir(), 'minepos-db-doctor-');

        if ($path === false) {
            $this->fail('Tidak dapat membuat file SQLite sementara untuk test db:doctor.');
        }

        $this->tempDatabases[] = $path;

        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');

        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }

        $pdo = null;

        return $path;
    }

    private function configureSqlite(string $name, string $database, bool $foreignKeyConstraints = true): void
    {
        $this->connectionNames[] = $name;

        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => $foreignKeyConstraints,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ]);

        DB::purge($name);
    }
}
