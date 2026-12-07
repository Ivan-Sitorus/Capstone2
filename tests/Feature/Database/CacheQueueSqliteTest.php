<?php

namespace Tests\Feature\Database;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * P1-08: cache and queue use an explicit file-backed SQLite connection.
 *
 * The temp database is private to each test; no production or shared test
 * database is touched. The application defaults remain database/SQLite and
 * Vercel profile overrides stay in env (CACHE_STORE=array, libsql connection).
 */
class CacheQueueSqliteTest extends TestCase
{
    private string $databasePath;

    private string $connectionName = 'p108_sqlite';

    protected function setUp(): void
    {
        parent::setUp();

        $path = tempnam(sys_get_temp_dir(), 'minepos-p108-');

        if ($path === false) {
            $this->fail('Tidak dapat membuat file SQLite sementara untuk test P1-08.');
        }

        $this->databasePath = $path;

        config()->set("database.connections.{$this->connectionName}", [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ]);

        DB::purge($this->connectionName);

        $this->createOperationalSchema();
    }

    protected function tearDown(): void
    {
        DB::purge($this->connectionName);

        if (isset($this->databasePath)) {
            foreach ([$this->databasePath, $this->databasePath.'-wal', $this->databasePath.'-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        parent::tearDown();
    }

    public function test_cache_and_queue_configuration_is_explicit_sqlite(): void
    {
        $this->assertSame('database', config('cache.stores.database.driver'));
        $this->assertSame('sqlite', config('cache.stores.database.connection'));
        $this->assertSame('sqlite', config('cache.stores.database.lock_connection'));

        $this->assertSame('database', config('queue.connections.database.driver'));
        $this->assertSame('sqlite', config('queue.connections.database.connection'));
        $this->assertTrue(config('queue.connections.database.after_commit'));

        $this->assertSame('database-uuids', config('queue.failed.driver'));
        $this->assertSame('sqlite', config('queue.failed.database'));
        $this->assertSame('failed_jobs', config('queue.failed.table'));
        $this->assertSame('sqlite', config('queue.batching.database'));

        $this->assertSame(1900, config('queue.connections.database.retry_after'));
        $this->assertGreaterThan(
            (int) config('limits.export_job_timeout'),
            (int) config('queue.connections.database.retry_after'),
            'retry_after harus lebih besar dari timeout job ekspor.',
        );
    }

    public function test_database_cache_store_round_trips_on_a_sqlite_file(): void
    {
        $this->useDatabaseStores();

        $cache = Cache::store('database');

        $this->assertTrue($cache->put('p108-key', ['value' => 'ok'], 60));
        $this->assertSame(['value' => 'ok'], $cache->get('p108-key'));

        $row = DB::connection($this->connectionName)
            ->table('cache')
            ->where('key', 'p108-cache-p108-key')
            ->first();

        $this->assertNotNull($row, 'Baris cache harus tersimpan di tabel cache SQLite.');
        $this->assertSame(1, DB::connection($this->connectionName)->table('cache')->count());
        $this->assertSame('sqlite', DB::connection($this->connectionName)->getDriverName());
        $this->assertFileExists($this->databasePath);

        $cache->forget('p108-key');

        $this->assertNull($cache->get('p108-key'));
        $this->assertSame(0, DB::connection($this->connectionName)->table('cache')->count());
    }

    public function test_database_queue_defers_dispatch_until_transaction_commits(): void
    {
        $this->useDatabaseStores();

        $this->assertTrue(config('queue.connections.database.after_commit'));
        $this->assertSame('database', config('queue.default'));

        DB::connection($this->connectionName)->transaction(function (): void {
            dispatch(new CacheQueueSqliteProbeJob('commit'));

            $this->assertSame(0, $this->jobCount(), 'Job tidak boleh terlihat sebelum commit.');
        });

        $this->assertSame(1, $this->jobCount(), 'Job harus tersedia setelah transaksi commit.');

        $payload = (string) DB::connection($this->connectionName)->table('jobs')->value('payload');
        $this->assertStringContainsString('CacheQueueSqliteProbeJob', $payload);
    }

    public function test_job_from_rolled_back_transaction_is_not_left_behind(): void
    {
        $this->useDatabaseStores();

        try {
            DB::connection($this->connectionName)->transaction(function (): void {
                dispatch(new CacheQueueSqliteProbeJob('rollback'));

                throw new RuntimeException('rollback disengaja');
            });

            $this->fail('Transaksi seharusnya melempar exception rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('rollback disengaja', $e->getMessage());
        }

        $this->assertSame(0, $this->jobCount(), 'Rollback tidak boleh meninggalkan job yatim.');
    }

    public function test_atomic_enqueue_rolls_back_with_the_transaction_when_after_commit_is_disabled(): void
    {
        $this->useDatabaseStores();
        config()->set('queue.connections.database.after_commit', false);

        try {
            DB::connection($this->connectionName)->transaction(function (): void {
                dispatch(new CacheQueueSqliteProbeJob('atomic'));

                $this->assertSame(1, $this->jobCount(), 'Mode atomik menulis job di transaksi yang sama.');

                throw new RuntimeException('rollback disengaja');
            });

            $this->fail('Transaksi seharusnya melempar exception rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('rollback disengaja', $e->getMessage());
        }

        $this->assertSame(0, $this->jobCount(), 'Job ikut rollback bersama transaksi bisnis.');
    }

    public function test_queued_job_survives_an_unrelated_transaction_rollback(): void
    {
        $this->useDatabaseStores();

        dispatch(new CacheQueueSqliteProbeJob('survives'));

        $this->assertSame(1, $this->jobCount());

        try {
            DB::connection($this->connectionName)->transaction(function (): void {
                $this->assertSame(1, $this->jobCount());

                throw new RuntimeException('rollback tidak terkait');
            });

            $this->fail('Transaksi seharusnya melempar exception rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('rollback tidak terkait', $e->getMessage());
        }

        $this->assertSame(1, $this->jobCount(), 'Job yang sudah terkirim tidak boleh hilang karena rollback lain.');
    }

    public function test_jobs_table_uses_the_sqlite_connection(): void
    {
        $this->useDatabaseStores();

        $queue = Queue::connection('database');

        $this->assertInstanceOf(DatabaseQueue::class, $queue);

        $connection = $queue->getDatabase();

        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertSame($this->connectionName, $connection->getName());
        $this->assertSame($this->databasePath, $connection->getConfig('database'));

        $schema = Schema::connection($this->connectionName);

        $this->assertTrue($schema->hasTable('jobs'));
        $this->assertTrue($schema->hasColumns('jobs', [
            'id',
            'queue',
            'payload',
            'attempts',
            'reserved_at',
            'available_at',
            'created_at',
        ]));

        $this->assertSame(0, $queue->size());
    }

    public function test_failed_jobs_are_recorded_on_sqlite_with_database_uuid_driver(): void
    {
        $this->useDatabaseStores();

        $this->app->forgetInstance('queue.failer');

        $payload = json_encode([
            'uuid' => 'p108-failed-uuid',
            'displayName' => CacheQueueSqliteProbeJob::class,
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'data' => ['commandName' => CacheQueueSqliteProbeJob::class],
        ], JSON_THROW_ON_ERROR);

        $uuid = app('queue.failer')->log(
            'database',
            'default',
            $payload,
            new RuntimeException('job gagal untuk uji P1-08'),
        );

        $this->assertSame('p108-failed-uuid', $uuid);

        $row = DB::connection($this->connectionName)
            ->table('failed_jobs')
            ->where('uuid', $uuid)
            ->first();

        $this->assertNotNull($row, 'Failed job harus tercatat di tabel failed_jobs SQLite.');
        $this->assertSame('database', $row->connection);
        $this->assertSame('default', $row->queue);
        $this->assertStringContainsString('job gagal untuk uji P1-08', $row->exception);
    }

    private function useDatabaseStores(): void
    {
        config([
            'cache.default' => 'database',
            'cache.prefix' => 'p108-cache-',
            'cache.stores.database.driver' => 'database',
            'cache.stores.database.connection' => $this->connectionName,
            'cache.stores.database.table' => 'cache',
            'cache.stores.database.lock_connection' => $this->connectionName,
            'cache.stores.database.lock_table' => 'cache_locks',
            'queue.default' => 'database',
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => $this->connectionName,
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
            'queue.connections.database.retry_after' => 1900,
            'queue.connections.database.after_commit' => true,
            'queue.failed.driver' => 'database-uuids',
            'queue.failed.database' => $this->connectionName,
            'queue.failed.table' => 'failed_jobs',
        ]);

        Cache::forgetDriver('database');
        $this->app->forgetInstance('queue.failer');
    }

    private function jobCount(): int
    {
        return DB::connection($this->connectionName)->table('jobs')->count();
    }

    private function createOperationalSchema(): void
    {
        $schema = Schema::connection($this->connectionName);

        $schema->create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        $schema->create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });

        $schema->create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $schema->create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        $schema->create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }
}

class CacheQueueSqliteProbeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $marker) {}
}
