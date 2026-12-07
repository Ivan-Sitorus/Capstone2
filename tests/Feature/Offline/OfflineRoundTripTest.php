<?php

namespace Tests\Feature\Offline;

use App\Support\Manifest;
use Illuminate\Support\Facades\DB;

/**
 * P2-08: export dari database berisi -> import ke database baru yang kosong
 * menghasilkan jumlah baris dan checksum file data yang sama untuk semua
 * tabel, dan import ulang tidak menggandakan baris.
 */
class OfflineRoundTripTest extends OfflineTestCase
{
    public function test_round_trip_preserves_row_counts_and_content_hash_for_every_table(): void
    {
        $source = $this->readManifest($this->exportDirectory);

        $this->assertGreaterThan(0, $source['counts']['orders']);
        $this->assertGreaterThan(0, $source['counts']['order_items']);
        $this->assertGreaterThan(0, $source['counts']['order_payments']);
        $this->assertGreaterThan(0, $source['counts']['menus']);
        $this->assertGreaterThan(0, $source['counts']['ingredients']);
        $this->assertGreaterThan(0, $source['counts']['stock_movements']);
        $this->assertGreaterThan(0, $source['counts']['datamining_runs']);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', ['directory' => $this->exportDirectory])
            ->assertExitCode(0);

        $this->assertDatabaseMatchesManifest($source);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $target = $this->exportFromTarget($this->secondExportDirectory);

        $this->assertSame($source['counts'], $target['counts']);
        $this->assertSame($source['total_rows'], $target['total_rows']);

        foreach ($source['tables'] as $index => $entry) {
            $this->assertSame($entry['name'], $target['tables'][$index]['name']);
            $this->assertSame($entry['rows'], $target['tables'][$index]['rows'], $entry['name']);
            $this->assertSame($entry['sha256'], $target['tables'][$index]['sha256'], $entry['name']);
            $this->assertSame($entry['bytes'], $target['tables'][$index]['bytes'], $entry['name']);
        }
    }

    public function test_reimport_does_not_duplicate_rows(): void
    {
        $this->migrateTargetDatabase();

        $this->artisan('offline:import', ['directory' => $this->exportDirectory])
            ->assertExitCode(0);
        $afterFirstImport = $this->tableCounts();

        $this->artisan('offline:import', ['directory' => $this->exportDirectory])
            ->assertExitCode(0);

        $this->assertSame($afterFirstImport, $this->tableCounts());
    }

    public function test_import_refuses_to_merge_foreign_rows_from_a_non_empty_target(): void
    {
        $this->migrateTargetDatabase();

        DB::table('cafe_tables')->insert([
            'table_number' => 999,
            'short_code' => 'ZZ9',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('offline:import', ['directory' => $this->exportDirectory])
            ->expectsOutputToContain('Target database tidak kosong')
            ->assertExitCode(1);

        $this->assertSame(1, DB::table('cafe_tables')->count());
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_database_error_rolls_back_every_table(): void
    {
        // Duplikasi order_code membuat unique constraint gagal di tengah
        // import. Transaksi harus mengembalikan seluruh tabel ke kondisi awal.
        $relative = Manifest::tableFile('orders');
        $path = $this->exportDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $lines = file($path, FILE_IGNORE_NEW_LINES);

        $this->assertIsArray($lines);
        $this->assertGreaterThanOrEqual(2, count($lines));

        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        $second['data']['order_code'] = $first['data']['order_code'];
        $lines[1] = json_encode($second, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        file_put_contents($path, implode("\n", $lines)."\n");
        $this->rewriteManifestChecksum($this->exportDirectory, $relative);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', ['directory' => $this->exportDirectory])
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }
}
