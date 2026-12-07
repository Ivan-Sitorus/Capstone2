<?php

namespace App\Console\Commands;

use App\Support\Manifest;
use App\Support\PublicId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Import hasil `offline:export` ke database SQLite kosong (P2-08 v1 CLI).
 *
 * Kontrak v1: mode restore. Target boleh kosong atau berisi hasil import
 * sebelumnya; baris target yang tidak ada di export ditolak agar import tidak
 * diam-diam mencampur dua dataset. Semua penulisan berada dalam satu
 * transaksi: kegagalan apa pun (checksum, JSONL, referensi, constraint)
 * membatalkan seluruh import.
 *
 * Identitas memakai `public_id` (atau `cafe_tables.table_number` /
 * `app_settings.key` untuk tabel tanpa public_id). Auto-increment id target
 * tidak pernah diasumsikan sama dengan sumber.
 */
class OfflineImport extends Command
{
    /** @var array<string, array<string, string>> */
    private array $columnTypes = [];

    /** @var array<string, array<string, int>> */
    private array $resolvedReferences = [];

    protected $signature = 'offline:import
        {directory : Direktori hasil offline:export}
        {--dry-run : Validasi schema, checksum, dan JSONL tanpa menulis}
        {--mode=restore : Mode import; v1 hanya mendukung restore}';

    protected $description = 'Import manifest + JSONL ke database kosong secara transaksional dan idempoten';

    public function handle(): int
    {
        $directory = $this->argument('directory');

        if (! is_string($directory) || trim($directory) === '') {
            $this->error('offline:import membutuhkan direktori export.');

            return self::FAILURE;
        }

        $directory = rtrim(trim($directory), '/\\');
        $mode = $this->option('mode');
        $dryRun = (bool) $this->option('dry-run');

        if ($mode !== 'restore') {
            $this->error(sprintf(
                'Mode import [%s] tidak didukung. v1 hanya menyediakan --mode=restore.',
                is_string($mode) ? $mode : get_debug_type($mode),
            ));

            return self::FAILURE;
        }

        try {
            $manifest = Manifest::read($directory);
            Manifest::validate($manifest);
            $this->assertSchemaVersion($manifest);
            $this->assertTablesExist();

            // Parse dan verifikasi seluruh file sebelum satu baris pun ditulis.
            $inspection = Manifest::inspect($directory, $manifest);

            if ($dryRun) {
                $this->assertRestoreTarget($inspection['identities']);
                $this->reportDryRun($manifest, $inspection['counts']);

                return self::SUCCESS;
            }

            $stats = DB::transaction(function () use ($directory, $manifest, $inspection): array {
                $this->assertRestoreTarget($inspection['identities']);

                return $this->importTables($directory, $manifest);
            });

            $this->reportImported($manifest, $stats);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('offline:import gagal: '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertSchemaVersion(array $manifest): void
    {
        $target = Manifest::databaseSchemaVersion();
        $exported = (int) $manifest['schema_version'];

        if ($exported !== $target) {
            throw new RuntimeException(sprintf(
                'Schema version tidak didukung: export=%d target=%d. '
                .'Samakan versi skema (app_settings.schema_version) sebelum import; '
                .'jangan memaksa import lintas versi.',
                $exported,
                $target,
            ));
        }
    }

    private function assertTablesExist(): void
    {
        foreach (Manifest::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Tabel {$table} tidak ditemukan di target. Jalankan `php artisan migrate --force` terlebih dahulu."
                );
            }

            if (in_array($table, PublicId::TABLES, true) && ! Schema::hasColumn($table, PublicId::COLUMN)) {
                throw new RuntimeException("Kolom public_id tidak ditemukan pada tabel {$table} di target.");
            }
        }
    }

    /**
     * Target harus kosong, atau hanya berisi baris yang juga ada di export
     * (re-run idempoten). Baris asing ditolak agar tidak terjadi merge diam.
     *
     * @param  array<string, array<string, true>>  $identities
     */
    private function assertRestoreTarget(array $identities): void
    {
        foreach (Manifest::TABLES as $table) {
            $existing = DB::table($table)->count();

            if ($existing === 0) {
                continue;
            }

            $incoming = $identities[$table] ?? [];

            foreach ($this->targetIdentities($table) as $identity) {
                if (! isset($incoming[$identity])) {
                    throw new RuntimeException(sprintf(
                        'Target database tidak kosong: tabel %s berisi baris (%s) yang tidak ada di export. '
                        .'v1 restore hanya menerima database kosong atau hasil import export yang sama.',
                        $table,
                        $identity,
                    ));
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function targetIdentities(string $table): array
    {
        if (in_array($table, PublicId::TABLES, true)) {
            $identities = [];

            foreach (DB::table($table)->pluck(PublicId::COLUMN) as $publicId) {
                if (! is_string($publicId) || ! PublicId::isValid($publicId)) {
                    throw new RuntimeException("Target tabel {$table} memiliki baris tanpa public_id yang valid.");
                }

                $identities[] = 'public_id:'.$publicId;
            }

            return $identities;
        }

        return match ($table) {
            'cafe_tables' => DB::table($table)->pluck('table_number')
                ->map(static fn ($value): string => 'table_number:'.Manifest::encode($value))
                ->all(),
            'app_settings' => DB::table($table)->pluck('key')
                ->map(static fn ($value): string => 'key:'.$value)
                ->all(),
            'menu_ingredients' => $this->menuIngredientIdentities(),
            default => throw new RuntimeException("Tabel {$table} tidak memiliki identitas target."),
        };
    }

    /**
     * @return list<string>
     */
    private function menuIngredientIdentities(): array
    {
        $rows = DB::table('menu_ingredients as mi')
            ->leftJoin('menus as m', 'm.id', '=', 'mi.menu_id')
            ->leftJoin('ingredients as i', 'i.id', '=', 'mi.ingredient_id')
            ->select(['m.public_id as menu_public_id', 'i.public_id as ingredient_public_id'])
            ->get();

        $identities = [];

        foreach ($rows as $row) {
            $menuPublicId = $row->menu_public_id ?? '?';
            $ingredientPublicId = $row->ingredient_public_id ?? '?';
            $identities[] = 'pair:'.$menuPublicId.'|'.$ingredientPublicId;
        }

        return $identities;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, array{rows: int, inserted: int, updated: int}>
     */
    private function importTables(string $directory, array $manifest): array
    {
        $stats = [];

        foreach (Manifest::TABLES as $table) {
            $entry = $this->manifestEntry($manifest, $table);
            $path = $this->dataPath($directory, $entry['file']);
            $types = $this->columnTypes($table);
            $inserted = 0;
            $updated = 0;
            $rows = 0;

            foreach (Manifest::records($path) as $record) {
                Manifest::validateRecord($table, $record);
                $attributes = $this->attributesFor($table, $record, $types);
                $identity = $this->identityAttributes($table, $record, $attributes);
                $exists = DB::table($table)->where($identity)->exists();

                DB::table($table)->updateOrInsert($identity, $attributes);

                $exists ? $updated++ : $inserted++;
                $rows++;
            }

            $actual = DB::table($table)->count();

            if ($actual !== $entry['rows']) {
                throw new RuntimeException(sprintf(
                    'Jumlah baris %s setelah import tidak cocok: manifest=%d actual=%d.',
                    $table,
                    $entry['rows'],
                    $actual,
                ));
            }

            $stats[$table] = ['rows' => $rows, 'inserted' => $inserted, 'updated' => $updated];
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $types
     * @return array<string, mixed>
     */
    private function attributesFor(string $table, array $record, array $types): array
    {
        $data = $record['data'];
        $ignored = ['id'];

        if (in_array($table, PublicId::TABLES, true)) {
            $ignored[] = PublicId::COLUMN;
        }

        $expected = array_values(array_diff(array_keys($types), $ignored));
        $missing = array_values(array_diff($expected, array_keys($data)));
        $unknown = array_values(array_diff(array_keys($data), $expected));

        if ($missing !== []) {
            throw new RuntimeException("Record {$table} kehilangan kolom: ".implode(', ', $missing).'.');
        }

        if ($unknown !== []) {
            throw new RuntimeException("Record {$table} memiliki kolom tak dikenal: ".implode(', ', $unknown).'.');
        }

        $jsonColumns = Manifest::JSON_COLUMNS[$table] ?? [];
        $attributes = [];

        foreach ($data as $column => $value) {
            if (in_array($column, $jsonColumns, true)) {
                if ($value !== null && ! is_array($value)) {
                    throw new RuntimeException("Kolom {$table}.{$column} harus objek/array JSON atau null.");
                }

                $attributes[$column] = $value === null ? null : Manifest::encode($value);

                continue;
            }

            if (is_array($value)) {
                throw new RuntimeException("Kolom {$table}.{$column} tidak boleh objek/array.");
            }

            $attributes[$column] = $this->importValue($table, $column, $value, $types[$column]);
        }

        foreach (Manifest::REFERENCES[$table] ?? [] as $column => $referenceTable) {
            $reference = $record['refs'][$column] ?? null;

            $attributes[$column] = $reference === null
                ? null
                : $this->resolveReference($referenceTable, $reference);
        }

        if (in_array($table, PublicId::TABLES, true)) {
            $attributes[PublicId::COLUMN] = $record['public_id'];
        }

        return $attributes;
    }

    private function importValue(string $table, string $column, mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = strtolower($type);

        return match (true) {
            $type === 'integer' || $type === 'int'
                || str_starts_with($type, 'bigint') || str_starts_with($type, 'smallint') => (int) $value,
            str_starts_with($type, 'tinyint') || $type === 'boolean' || $type === 'bool' => (bool) $value,
            str_starts_with($type, 'numeric') || str_starts_with($type, 'decimal') => Manifest::decimal($value),
            default => (string) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function identityAttributes(string $table, array $record, array $attributes): array
    {
        if (in_array($table, PublicId::TABLES, true)) {
            return [PublicId::COLUMN => $record['public_id']];
        }

        return match ($table) {
            'cafe_tables' => ['table_number' => $attributes['table_number']],
            'app_settings' => ['key' => $attributes['key']],
            'menu_ingredients' => [
                'menu_id' => $attributes['menu_id'],
                'ingredient_id' => $attributes['ingredient_id'],
            ],
            default => throw new RuntimeException("Tabel {$table} tidak memiliki identity upsert."),
        };
    }

    /**
     * @param  array<string, mixed>  $reference
     */
    private function resolveReference(string $table, array $reference): int
    {
        if ($table === 'cafe_tables') {
            $tableNumber = $reference['table_number'] ?? null;

            if (! is_int($tableNumber)) {
                throw new RuntimeException('Referensi cafe_tables.table_number harus integer.');
            }

            $key = 'table_number:'.$tableNumber;
            $cached = $this->resolvedReferences[$table][$key] ?? null;

            if ($cached !== null) {
                return $cached;
            }

            $id = DB::table('cafe_tables')->where('table_number', $tableNumber)->value('id');

            if ($id === null) {
                throw new RuntimeException(
                    "Referensi cafe_tables.table_number={$tableNumber} tidak ditemukan di target."
                );
            }

            return $this->resolvedReferences[$table][$key] = (int) $id;
        }

        $publicId = $reference['public_id'] ?? null;

        if (! is_string($publicId) || ! PublicId::isValid($publicId)) {
            throw new RuntimeException("Referensi {$table}.public_id harus ULID.");
        }

        $key = 'public_id:'.$publicId;
        $cached = $this->resolvedReferences[$table][$key] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $id = DB::table($table)->where(PublicId::COLUMN, $publicId)->value('id');

        if ($id === null) {
            throw new RuntimeException(
                "Referensi {$table}.public_id={$publicId} tidak ditemukan di target; "
                .'pastikan tabel parent diekspor dan diimpor lebih dahulu.'
            );
        }

        return $this->resolvedReferences[$table][$key] = (int) $id;
    }

    /**
     * @return array<string, string>
     */
    private function columnTypes(string $table): array
    {
        if (isset($this->columnTypes[$table])) {
            return $this->columnTypes[$table];
        }

        $types = [];

        foreach (Schema::getColumns($table) as $column) {
            $name = (string) ($column['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $types[$name] = strtolower((string) ($column['type_name'] ?? $column['type'] ?? ''));
        }

        return $this->columnTypes[$table] = $types;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function manifestEntry(array $manifest, string $table): array
    {
        foreach ($manifest['tables'] as $entry) {
            if (($entry['name'] ?? null) === $table) {
                return $entry;
            }
        }

        throw new RuntimeException("Manifest tidak memuat tabel {$table}.");
    }

    private function dataPath(string $directory, string $file): string
    {
        if (str_contains($file, '..')
            || str_starts_with($file, '/')
            || str_starts_with($file, '\\')
            || preg_match('/^[A-Za-z]:/', $file) === 1) {
            throw new RuntimeException("Path file data tidak aman: {$file}");
        }

        return $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, int>  $counts
     */
    private function reportDryRun(array $manifest, array $counts): void
    {
        $rows = [];

        foreach (Manifest::TABLES as $table) {
            $rows[] = [
                $table,
                $counts[$table] ?? 0,
                DB::table($table)->count(),
            ];
        }

        $this->table(['Table', 'Would import', 'Target now'], $rows);
        $this->info(sprintf(
            'Dry run OK: schema_version=%d, checksum, dan JSONL valid; %d baris siap diimpor; tidak ada baris ditulis.',
            $manifest['schema_version'],
            $manifest['total_rows'],
        ));
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, array{rows: int, inserted: int, updated: int}>  $stats
     */
    private function reportImported(array $manifest, array $stats): void
    {
        $rows = [];

        foreach (Manifest::TABLES as $table) {
            $row = $stats[$table] ?? ['rows' => 0, 'inserted' => 0, 'updated' => 0];
            $rows[] = [$table, $row['rows'], $row['inserted'], $row['updated']];
        }

        $this->table(['Table', 'Rows', 'Inserted', 'Updated'], $rows);
        $this->info(sprintf(
            'offline:import OK: %d tabel, %d baris (schema_version=%d).',
            count($stats),
            $manifest['total_rows'],
            $manifest['schema_version'],
        ));
    }
}
