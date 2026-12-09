<?php

namespace Tests\Feature\Offline;

use App\Models\DataminingRun;
use App\Support\Manifest;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

/**
 * Basis test P2-08: satu database sumber yang di-seed, satu database target
 * kosong, dan direktori export sementara per test. Semua file dibersihkan di
 * tearDown; tidak ada test yang menyentuh database pengembangan.
 */
abstract class OfflineTestCase extends TestCase
{
    protected string $sourceDatabasePath;

    protected string $targetDatabasePath;

    protected string $exportDirectory;

    protected string $secondExportDirectory;

    protected string $temporaryRoot;

    private string $previousDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-offline-'.bin2hex(random_bytes(8));

        if (! mkdir($this->temporaryRoot, 0777, true) && ! is_dir($this->temporaryRoot)) {
            $this->fail('Tidak dapat membuat direktori sementara untuk test P2-08.');
        }

        $this->sourceDatabasePath = $this->temporaryRoot.DIRECTORY_SEPARATOR.'source.sqlite';
        $this->targetDatabasePath = $this->temporaryRoot.DIRECTORY_SEPARATOR.'target.sqlite';
        $this->exportDirectory = $this->temporaryRoot.DIRECTORY_SEPARATOR.'export';
        $this->secondExportDirectory = $this->temporaryRoot.DIRECTORY_SEPARATOR.'export-2';
        $this->previousDatabase = (string) config('database.connections.sqlite.database');

        $this->useDatabase($this->sourceDatabasePath);
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $this->seed();
        $this->createDataminingRun();

        DB::table('app_settings')->update(['schema_version' => Manifest::DEFAULT_SCHEMA_VERSION]);

        // P2-08 memakai bundle plaintext agar test format lama tetap menjadi
        // regression test backward compatibility P7-07.
        $this->artisan('offline:export', [
            '--output' => $this->exportDirectory,
            '--no-encrypt' => true,
        ])->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        if ($this->previousDatabase !== '') {
            config()->set('database.connections.sqlite.database', $this->previousDatabase);
        }

        $this->deleteDirectory($this->temporaryRoot);

        parent::tearDown();
    }

    protected function useDatabase(string $path): void
    {
        if ($path !== ':memory:' && ! file_exists($path)) {
            touch($path);
        }

        config()->set('database.connections.sqlite.database', $path);
        DB::purge('sqlite');
    }

    protected function temporaryPath(string $name): string
    {
        return $this->temporaryRoot.DIRECTORY_SEPARATOR.$name;
    }

    protected function migrateTargetDatabase(): void
    {
        $this->useDatabase($this->targetDatabasePath);
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    /**
     * @return array<string, mixed>
     */
    protected function readManifest(string $directory): array
    {
        $path = $directory.DIRECTORY_SEPARATOR.Manifest::MANIFEST_FILE;
        $raw = file_get_contents($path);

        $this->assertNotFalse($raw, "Manifest tidak dapat dibaca: {$path}");

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function exportFromTarget(string $directory): array
    {
        $this->artisan('offline:export', [
            '--output' => $directory,
            '--no-encrypt' => true,
        ])->assertExitCode(0);

        return $this->readManifest($directory);
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    protected function tableCounts(array $tables = Manifest::TABLES): array
    {
        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * Perbarui checksum/bytes manifest setelah file data diubah sengaja.
     */
    protected function rewriteManifestChecksum(string $directory, string $relativeFile): void
    {
        $manifest = $this->readManifest($directory);
        $path = $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeFile);
        $sha256 = hash_file('sha256', $path);
        $bytes = filesize($path);

        $this->assertNotFalse($sha256);
        $this->assertNotFalse($bytes);

        foreach ($manifest['tables'] as &$entry) {
            if (($entry['file'] ?? null) === $relativeFile) {
                $entry['sha256'] = strtolower($sha256);
                $entry['bytes'] = $bytes;
            }
        }
        unset($entry);

        foreach ($manifest['files'] as &$entry) {
            if (($entry['path'] ?? null) === $relativeFile) {
                $entry['sha256'] = strtolower($sha256);
                $entry['bytes'] = $bytes;
            }
        }
        unset($entry);

        file_put_contents(
            $directory.DIRECTORY_SEPARATOR.Manifest::MANIFEST_FILE,
            Manifest::encode($manifest, true)."\n",
        );
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    protected function assertDatabaseMatchesManifest(array $manifest): void
    {
        foreach ($manifest['tables'] as $entry) {
            $this->assertSame(
                $entry['rows'],
                DB::table($entry['name'])->count(),
                "Jumlah baris {$entry['name']} tidak cocok dengan manifest.",
            );
        }
    }

    private function createDataminingRun(): void
    {
        DataminingRun::create([
            'type' => 'association',
            'status' => 'completed',
            'parameters' => [
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-05',
            ],
            'payload' => DataminingPayloadFixtures::association(),
        ]);
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
