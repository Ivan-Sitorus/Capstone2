<?php

namespace Tests\Feature\Offline;

use App\Support\Manifest;

/**
 * P2-08: `offline:import --dry-run` memvalidasi schema version, checksum,
 * keberadaan file, dan bentuk JSONL tanpa menulis satu baris pun.
 */
class OfflineImportValidationTest extends OfflineTestCase
{
    public function test_dry_run_reports_rows_without_writing(): void
    {
        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Dry run OK')
            ->assertExitCode(0);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_tampered_checksum(): void
    {
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'orders.jsonl';
        $raw = (string) file_get_contents($path);
        $raw[10] = $raw[10] === 'X' ? 'Y' : 'X';
        file_put_contents($path, $raw);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Checksum')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_wrong_schema_version(): void
    {
        $manifest = $this->readManifest($this->exportDirectory);
        $manifest['schema_version'] = 999;
        file_put_contents(
            $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::MANIFEST_FILE,
            Manifest::encode($manifest, true)."\n",
        );

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Schema version tidak didukung')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_missing_data_file(): void
    {
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'orders.jsonl';
        $this->assertFileExists($path);
        unlink($path);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('File data hilang')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_malformed_jsonl_even_with_matching_checksum(): void
    {
        $relative = Manifest::tableFile('orders');
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        file_put_contents($path, file_get_contents($path)."{not json}\n");
        $this->rewriteManifestChecksum($this->exportDirectory, $relative);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('JSONL tidak valid')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_non_uuid_public_id(): void
    {
        $relative = Manifest::tableFile('orders');
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertNotEmpty($lines);

        $record = json_decode((string) $lines[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($record);
        $record['public_id'] = '01JORDER000000000000000001';
        $lines[0] = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($path, implode("\n", $lines)."\n");
        $this->rewriteManifestChecksum($this->exportDirectory, $relative);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('wajib memiliki public_id UUID')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_dry_run_rejects_unlisted_file_in_export_directory(): void
    {
        file_put_contents($this->exportDirectory.DIRECTORY_SEPARATOR.'chart.png', 'not-an-image');

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('File tidak terdaftar di manifest')
            ->assertExitCode(1);
    }

    public function test_import_rejects_unsupported_mode(): void
    {
        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $this->exportDirectory,
            '--mode' => 'merge',
        ])
            ->expectsOutputToContain('Mode import [merge] tidak didukung')
            ->assertExitCode(1);
    }
}
