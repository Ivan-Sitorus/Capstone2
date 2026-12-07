<?php

namespace Tests\Feature\Offline;

use App\Support\Manifest;
use App\Support\PublicId;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * P2-08: `offline:export` menghasilkan manifest + satu JSONL per tabel,
 * membawa `public_id`, dan tidak pernah menulis file gambar/chart.
 */
class OfflineExportTest extends OfflineTestCase
{
    public function test_export_writes_manifest_and_one_jsonl_per_table(): void
    {
        $manifest = $this->readManifest($this->exportDirectory);

        $this->assertSame(Manifest::MANIFEST_VERSION, $manifest['manifest_version']);
        $this->assertSame(Manifest::CHECKSUM_ALGORITHM, $manifest['checksum_algorithm']);
        $this->assertFalse($manifest['contains_secrets']);
        $this->assertSame(Manifest::TABLES, array_column($manifest['tables'], 'name'));
        $this->assertSame(Manifest::DEFAULT_SCHEMA_VERSION, $manifest['schema_version']);

        foreach ($manifest['tables'] as $entry) {
            $path = $this->exportDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $entry['file']);

            $this->assertFileExists($path);
            $this->assertSame($entry['bytes'], filesize($path), $entry['file']);
            $this->assertSame($entry['sha256'], strtolower((string) hash_file('sha256', $path)), $entry['file']);

            $lines = file($path, FILE_IGNORE_NEW_LINES);

            $this->assertIsArray($lines);
            $this->assertCount($entry['rows'], $lines, $entry['file']);
            $this->assertSame($entry['rows'], DB::table($entry['name'])->count(), $entry['name']);
        }

        $dataFiles = glob($this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'*.jsonl');

        $this->assertIsArray($dataFiles);
        $this->assertCount(count(Manifest::TABLES), $dataFiles);
    }

    public function test_manifest_and_export_directory_have_no_image_or_chart_references(): void
    {
        $manifestJson = (string) file_get_contents(
            $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::MANIFEST_FILE,
        );

        // Kontrak P2-08: manifest tidak boleh menyebut PNG/SVG/chart image.
        $this->assertSame(0, preg_match('/\.(png|svg)\b|chart/i', $manifestJson));

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->exportDirectory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            $this->assertSame(
                0,
                preg_match('/\.(png|svg)$/i', $file->getFilename()),
                'Export tidak boleh menulis file gambar: '.$file->getFilename(),
            );
        }
    }

    public function test_datamining_runs_are_exported_as_payload_v2_with_summary_tables_and_charts(): void
    {
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'datamining_runs.jsonl';
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertIsArray($lines);
        $this->assertCount(1, $lines);

        $record = json_decode((string) $lines[0], true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($record);
        $this->assertArrayNotHasKey('id', $record['data']);
        $this->assertTrue(PublicId::isValid($record['public_id']));

        $payload = $record['data']['payload'];

        $this->assertSame(2, $payload['payload_schema_version']);
        $this->assertArrayHasKey('summary', $payload);
        $this->assertArrayHasKey('tables', $payload);
        $this->assertArrayHasKey('charts', $payload);
        $this->assertArrayHasKey('frequent_items', $payload['charts']);
        $this->assertSame('bar', $payload['charts']['frequent_items']['type']);
        $this->assertArrayNotHasKey('image', $payload);
        $this->assertArrayNotHasKey('path', $payload);
    }

    public function test_every_business_row_carries_public_id_and_no_auto_increment_id(): void
    {
        foreach (array_intersect(Manifest::TABLES, PublicId::TABLES) as $table) {
            $path = $this->exportDirectory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.$table.'.jsonl';

            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                $this->assertTrue(PublicId::isValid($record['public_id']), $table);
                $this->assertArrayNotHasKey('id', $record['data'], $table);
                $this->assertArrayNotHasKey('public_id', $record['data'], $table);
            }
        }
    }
}
