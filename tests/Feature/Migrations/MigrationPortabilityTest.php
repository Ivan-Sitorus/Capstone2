<?php

namespace Tests\Feature\Migrations;

use Tests\TestCase;

/**
 * P2-01/P2-02: the active migration path is create-only, portable to the
 * SQLite family, and the three legacy data migrations live only in the
 * archive directory.
 */
class MigrationPortabilityTest extends TestCase
{
    private const USE_CURRENT_EXCEPTIONS = [
        '2026_06_28_000013_create_stock_adjustments_table.php',
        '2026_06_28_000015_create_cashier_histories_table.php',
        '2026_06_28_000019_create_jobs_tables.php',
        '2026_12_07_000003_create_operational_schema_tables.php',
    ];

    private const ARCHIVED_MIGRATIONS = [
        '2026_10_30_000001_normalize_ingredient_batch_codes.php',
        '2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php',
        '2026_10_31_000002_backfill_menu_ingredient_units.php',
    ];

    public function test_23_create_only_baseline_migrations_are_schema_only(): void
    {
        $files = $this->baselineMigrationFiles();

        $this->assertCount(23, $files);

        foreach ($files as $file) {
            $name = basename($file);
            $contents = (string) file_get_contents($file);

            $this->assertStringStartsWith('2026_06_28_', $name);
            $this->assertStringContainsString('Schema::create(', $contents, $name);

            foreach ([
                'DB::statement',
                'DB::unprepared',
                'DB::raw',
                'DB::table',
                '->insert(',
                '->update(',
                '->delete(',
                'Schema::table(',
                'Storage::',
                'Cache::',
            ] as $writePattern) {
                $this->assertStringNotContainsString($writePattern, $contents, "{$name} contains {$writePattern}");
            }
        }
    }

    public function test_additive_migration_is_guarded_schema_only_ddl(): void
    {
        $file = database_path('migrations/2026_12_07_000001_add_missing_foreign_key_and_filament_query_indexes.php');

        $this->assertFileExists($file);

        $contents = (string) file_get_contents($file);

        foreach ([
            'DB::statement',
            'DB::unprepared',
            'DB::raw',
            'DB::table',
            '->insert(',
            '->update(',
            '->delete(',
            'Storage::',
            'Cache::',
            'dropColumn',
            'renameColumn',
            'dropForeign',
            '->change(',
        ] as $forbiddenPattern) {
            $this->assertStringNotContainsString($forbiddenPattern, $contents, "Additive migration contains {$forbiddenPattern}");
        }

        $this->assertStringContainsString('Schema::table(', $contents);
        $this->assertStringContainsString('Schema::hasIndex(', $contents);
        $this->assertStringContainsString('$blueprint->index(', $contents);
        $this->assertStringContainsString('$blueprint->dropIndex(', $contents);
    }

    public function test_legacy_data_migrations_are_archived_and_not_active(): void
    {
        $active = array_map('basename', $this->migrationFiles());
        $archive = database_path('migrations-archive');

        foreach (self::ARCHIVED_MIGRATIONS as $migration) {
            $this->assertNotContains($migration, $active);
            $this->assertFileExists($archive.DIRECTORY_SEPARATOR.$migration);
        }

        $this->assertFileExists($archive.DIRECTORY_SEPARATOR.'README.md');
    }

    public function test_documented_use_current_exceptions_are_the_only_ones(): void
    {
        $actual = [];

        foreach ($this->migrationFiles() as $file) {
            if (str_contains((string) file_get_contents($file), 'useCurrent')) {
                $actual[] = basename($file);
            }
        }

        $this->assertSame(self::USE_CURRENT_EXCEPTIONS, $actual);
        $this->assertStringNotContainsString(
            'useCurrentOnUpdate',
            implode('', array_map('file_get_contents', $this->migrationFiles())),
        );
    }

    public function test_decimal_json_and_uuid_columns_are_declared_consistently(): void
    {
        $contents = [];

        foreach ($this->migrationFiles() as $file) {
            $contents[basename($file)] = (string) file_get_contents($file);
        }

        $decimalColumns = [];
        $jsonColumns = [];
        $uuidColumns = [];

        foreach ($contents as $name => $sql) {
            preg_match_all('/\$table->decimal\(\'([^\']+)\',\s*10,\s*3\)/', $sql, $matches);
            $decimalColumns = array_merge($decimalColumns, $matches[1]);

            preg_match_all('/\$table->json\(\'([^\']+)\'\)/', $sql, $matches);
            $jsonColumns = array_merge($jsonColumns, $matches[1]);

            preg_match_all('/\$table->uuid\(\'([^\']+)\'\)/', $sql, $matches);
            $uuidColumns = array_merge($uuidColumns, $matches[1]);

            $this->assertSame(
                substr_count($sql, '$table->decimal('),
                preg_match_all('/\$table->decimal\(\'[^\']+\',\s*10,\s*3\)/', $sql),
                "{$name} must declare every decimal as (10, 3)",
            );
        }

        $this->assertCount(10, $decimalColumns);
        $this->assertSame(
            ['parameters', 'payload'],
            $jsonColumns,
            'JSON columns are nullable text payloads in datamining_runs',
        );
        $this->assertSame(
            ['receipt_token'],
            $uuidColumns,
            'orders.receipt_token is the only UUID-typed column',
        );
    }

    public function test_explicit_foreign_keys_reference_only_earlier_tables(): void
    {
        $created = [];

        foreach ($this->migrationFiles() as $file) {
            $contents = (string) file_get_contents($file);
            $name = basename($file);

            preg_match_all('/Schema::create\(\'([^\']+)\'/', $contents, $tables);

            preg_match_all('/constrained\(\'([^\']+)\'\)/', $contents, $references);
            foreach ($references[1] as $target) {
                $this->assertContains(
                    $target,
                    $created,
                    "{$name} references {$target} before it is created",
                );
            }

            $created = array_merge($created, $tables[1]);
        }

        $this->assertContains('users', $created);
        $this->assertContains('ingredient_batches', $created);
    }

    /** @return list<string> */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function baselineMigrationFiles(): array
    {
        return array_values(array_filter(
            $this->migrationFiles(),
            static fn (string $file): bool => str_starts_with(basename($file), '2026_06_28_'),
        ));
    }
}
