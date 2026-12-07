<?php

namespace Tests\Feature\Seeding;

use Illuminate\Support\Facades\DB;

/**
 * Point the default SQLite connection at a throwaway file for tests that run
 * `migrate:fresh` or seeders. The file is deleted in tearDown.
 */
trait InteractsWithTemporarySeedDatabase
{
    private ?string $temporarySeedDatabase = null;

    private string $previousSqliteDatabase = '';

    protected function useTemporarySeedDatabase(): void
    {
        $this->previousSqliteDatabase = (string) config('database.connections.sqlite.database');

        $path = tempnam(sys_get_temp_dir(), 'minepos_p2_06_');
        $this->assertNotFalse($path, 'Gagal membuat file SQLite sementara.');

        $this->temporarySeedDatabase = $path;
        config(['database.connections.sqlite.database' => $path]);
        DB::purge('sqlite');
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function migrateFresh(array $options = []): void
    {
        $this->artisan('migrate:fresh', array_merge(['--force' => true], $options))
            ->assertExitCode(0);
    }

    protected function cleanupTemporarySeedDatabase(): void
    {
        DB::purge('sqlite');

        if ($this->temporarySeedDatabase !== null) {
            foreach ([
                $this->temporarySeedDatabase,
                $this->temporarySeedDatabase.'-wal',
                $this->temporarySeedDatabase.'-shm',
            ] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            $this->temporarySeedDatabase = null;
        }

        if ($this->previousSqliteDatabase !== '') {
            config(['database.connections.sqlite.database' => $this->previousSqliteDatabase]);
        }

        DB::purge('sqlite');
    }
}
