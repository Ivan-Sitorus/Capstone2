<?php

namespace App\Support;

use FilesystemIterator;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Kontrak manifest + JSONL untuk `offline:export` / `offline:import` (P2-08).
 *
 * Tidak ada file gambar atau chart image di format ini. Chart data mining
 * hanya hidup sebagai chart spec JSON di dalam payload v2 pada baris
 * `datamining_runs`; manifest hanya berisi daftar tabel, jumlah baris, dan
 * checksum file data.
 *
 * Bentuk satu baris JSONL:
 * {
 *   "public_id": "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx", // wajib untuk 14 tabel bisnis
 *   "data": { ...kolom non-id... },
 *   "refs": {                          // foreign key via public_id/natural key
 *     "category_id": {"table": "menu_categories", "public_id": "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx"}
 *   }
 * }
 *
 * `id` auto-increment sengaja tidak pernah ditulis. Importer memakai
 * `public_id` (atau natural key `table_number`/`key` untuk tabel tanpa
 * public_id) sebagai identitas, bukan id target.
 */
final class Manifest
{
    public const MANIFEST_VERSION = '1.0';

    public const MANIFEST_FILE = 'manifest.json';

    public const DATA_DIRECTORY = 'data';

    public const CHECKSUM_ALGORITHM = 'sha256';

    /** Versi skema cadangan bila `app_settings.schema_version` masih NULL. */
    public const DEFAULT_SCHEMA_VERSION = 1;

    /**
     * Urutan tabel mengikuti foreign key: parent selalu sebelum child.
     *
     * @var list<string>
     */
    public const TABLES = [
        'users',
        'menu_categories',
        'cafe_tables',
        'app_settings',
        'ingredients',
        'menus',
        'menu_ingredients',
        'ingredient_batches',
        'orders',
        'order_items',
        'order_payments',
        'batch_payments',
        'stock_adjustments',
        'stock_movements',
        'cashier_histories',
        'datamining_runs',
    ];

    /**
     * Foreign key yang harus disimpan sebagai referensi identitas publik.
     *
     * @var array<string, array<string, string>>
     */
    public const REFERENCES = [
        'menus' => ['category_id' => 'menu_categories'],
        'menu_ingredients' => ['menu_id' => 'menus', 'ingredient_id' => 'ingredients'],
        'ingredient_batches' => ['ingredient_id' => 'ingredients'],
        'orders' => ['table_id' => 'cafe_tables', 'cashier_id' => 'users', 'processed_by' => 'users'],
        'order_items' => ['order_id' => 'orders', 'menu_id' => 'menus'],
        'order_payments' => ['order_id' => 'orders', 'cashier_id' => 'users'],
        'batch_payments' => ['ingredient_batch_id' => 'ingredient_batches'],
        'stock_adjustments' => ['ingredient_id' => 'ingredients', 'reported_by' => 'users'],
        'stock_movements' => [
            'ingredient_id' => 'ingredients',
            'ingredient_batch_id' => 'ingredient_batches',
            'order_id' => 'orders',
            'order_item_id' => 'order_items',
            'stock_adjustment_id' => 'stock_adjustments',
        ],
        'cashier_histories' => ['user_id' => 'users'],
    ];

    /**
     * Kolom JSON yang disimpan sebagai objek/array, bukan string JSON mentah.
     *
     * @var array<string, list<string>>
     */
    public const JSON_COLUMNS = [
        'datamining_runs' => ['parameters', 'payload'],
    ];

    /**
     * Nama file data untuk satu tabel.
     */
    public static function tableFile(string $table): string
    {
        return self::DATA_DIRECTORY.'/'.$table.'.jsonl';
    }

    /**
     * Kolom identitas yang dipakai sebagai natural key bila tabel tidak punya
     * `public_id`. Null berarti tabel tidak pernah menjadi target referensi.
     */
    public static function referenceColumn(string $table): ?string
    {
        if (in_array($table, PublicId::TABLES, true)) {
            return PublicId::COLUMN;
        }

        return match ($table) {
            'cafe_tables' => 'table_number',
            'app_settings' => 'key',
            default => null,
        };
    }

    /**
     * Versi skema database saat ini: `app_settings.schema_version` terbaru,
     * atau DEFAULT_SCHEMA_VERSION bila kolom belum pernah diisi.
     */
    public static function databaseSchemaVersion(): int
    {
        if (! Schema::hasTable('app_settings') || ! Schema::hasColumn('app_settings', 'schema_version')) {
            return self::DEFAULT_SCHEMA_VERSION;
        }

        $value = DB::table('app_settings')->whereNotNull('schema_version')->max('schema_version');

        return $value === null ? self::DEFAULT_SCHEMA_VERSION : (int) $value;
    }

    /**
     * Bentuk kanonis nilai decimal(10,3) agar export dan re-export setelah
     * import menghasilkan byte yang sama di SQLite NUMERIC affinity.
     */
    public static function decimal(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return self::trimDecimal(number_format($value, 3, '.', ''));
        }

        $string = trim((string) $value);

        if (preg_match('/^-?\d+(?:\.\d+)?$/', $string) !== 1) {
            throw new RuntimeException("Nilai decimal tidak valid: {$string}");
        }

        return self::trimDecimal($string);
    }

    private static function trimDecimal(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        if ($value === '' || $value === '-' || $value === '-0') {
            return '0';
        }

        return $value;
    }

    /**
     * Encode JSON deterministik untuk manifest maupun baris JSONL.
     */
    public static function encode(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR;

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        try {
            return json_encode($value, $flags);
        } catch (JsonException $exception) {
            throw new RuntimeException('JSON tidak dapat di-encode: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Bangun isi manifest dari entri tabel yang sudah ditulis.
     *
     * @param  list<array{name: string, file: string, rows: int, sha256: string, bytes: int}>  $tables
     * @return array<string, mixed>
     */
    public static function build(
        array $tables,
        int $schemaVersion,
        string $profile,
        string $terminalCode,
        ?string $deviceId,
        string $appVersion,
        string $createdAt,
    ): array {
        $counts = [];
        $files = [];

        foreach ($tables as $entry) {
            $counts[$entry['name']] = $entry['rows'];
            $files[] = [
                'path' => $entry['file'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
            ];
        }

        return [
            'manifest_version' => self::MANIFEST_VERSION,
            'app' => (string) config('app_meta.name', 'MinePOS'),
            'app_version' => $appVersion,
            'schema_version' => $schemaVersion,
            'profile' => $profile,
            'created_at' => $createdAt,
            'source' => [
                'terminal_code' => $terminalCode,
                'device_id' => $deviceId,
                'db_engine' => DB::connection()->getDriverName(),
            ],
            'tables' => $tables,
            'counts' => $counts,
            'total_rows' => array_sum($counts),
            'files' => $files,
            'checksum_algorithm' => self::CHECKSUM_ALGORITHM,
            // Password hash user adalah bagian backup, bukan secret aplikasi:
            // APP_KEY, token Turso, dan kredensial storage tidak pernah ikut.
            'contains_secrets' => false,
        ];
    }

    /**
     * Tulis manifest secara atomik agar import tidak pernah melihat file
     * setengah jadi.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function write(string $directory, array $manifest): void
    {
        $path = self::manifestPath($directory);
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(4));
        $json = self::encode($manifest, true)."\n";

        if (file_put_contents($temporary, $json) === false) {
            throw new RuntimeException("Manifest tidak dapat ditulis: {$temporary}");
        }

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Manifest tidak dapat dipindahkan ke: {$path}");
        }
    }

    /**
     * Baca manifest dari direktori export.
     *
     * @return array<string, mixed>
     */
    public static function read(string $directory): array
    {
        $path = self::manifestPath($directory);

        if (! is_file($path)) {
            throw new RuntimeException("Manifest tidak ditemukan: {$path}");
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException("Manifest tidak dapat dibaca: {$path}");
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Manifest bukan JSON valid: {$path} ({$exception->getMessage()})", 0, $exception);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException("Manifest harus berupa objek JSON: {$path}");
        }

        return $decoded;
    }

    /**
     * Validasi struktur manifest sebelum file data disentuh.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function validate(array $manifest): void
    {
        if (($manifest['manifest_version'] ?? null) !== self::MANIFEST_VERSION) {
            throw new RuntimeException(
                'manifest_version tidak didukung: '.var_export($manifest['manifest_version'] ?? null, true)
                .' (didukung: '.self::MANIFEST_VERSION.').'
            );
        }

        if (($manifest['checksum_algorithm'] ?? null) !== self::CHECKSUM_ALGORITHM) {
            throw new RuntimeException('checksum_algorithm harus '.self::CHECKSUM_ALGORITHM.'.');
        }

        if (($manifest['contains_secrets'] ?? null) !== false) {
            throw new RuntimeException('manifest.contains_secrets harus false.');
        }

        foreach (['app', 'app_version', 'profile'] as $key) {
            if (! isset($manifest[$key]) || ! is_string($manifest[$key]) || $manifest[$key] === '') {
                throw new RuntimeException("manifest.{$key} harus string tidak kosong.");
            }
        }

        if (! isset($manifest['schema_version']) || ! is_int($manifest['schema_version']) || $manifest['schema_version'] < 1) {
            throw new RuntimeException('manifest.schema_version harus integer >= 1.');
        }

        if (! isset($manifest['created_at']) || ! is_string($manifest['created_at'])
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $manifest['created_at']) !== 1) {
            throw new RuntimeException('manifest.created_at harus timestamp ISO-8601.');
        }

        if (! isset($manifest['source']) || ! is_array($manifest['source']) || array_is_list($manifest['source'])) {
            throw new RuntimeException('manifest.source harus objek.');
        }

        if (! isset($manifest['source']['terminal_code']) || ! is_string($manifest['source']['terminal_code'])) {
            throw new RuntimeException('manifest.source.terminal_code harus string.');
        }

        if (isset($manifest['source']['device_id']) && $manifest['source']['device_id'] !== null
            && ! is_string($manifest['source']['device_id'])) {
            throw new RuntimeException('manifest.source.device_id harus string atau null.');
        }

        if (! isset($manifest['tables']) || ! is_array($manifest['tables']) || ! array_is_list($manifest['tables'])) {
            throw new RuntimeException('manifest.tables harus daftar entri tabel.');
        }

        $entries = [];
        $totalRows = 0;

        foreach ($manifest['tables'] as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                throw new RuntimeException("manifest.tables[{$index}] harus objek.");
            }

            $name = $entry['name'] ?? null;

            if (! is_string($name) || ! in_array($name, self::TABLES, true)) {
                throw new RuntimeException("manifest.tables[{$index}].name bukan tabel yang dikenal.");
            }

            if (isset($entries[$name])) {
                throw new RuntimeException("manifest.tables memuat tabel ganda: {$name}.");
            }

            if (($entry['file'] ?? null) !== self::tableFile($name)) {
                throw new RuntimeException("manifest.tables[{$index}].file harus ".self::tableFile($name).'.');
            }

            if (! isset($entry['rows']) || ! is_int($entry['rows']) || $entry['rows'] < 0) {
                throw new RuntimeException("manifest.tables[{$index}].rows harus integer >= 0.");
            }

            if (! isset($entry['bytes']) || ! is_int($entry['bytes']) || $entry['bytes'] < 0) {
                throw new RuntimeException("manifest.tables[{$index}].bytes harus integer >= 0.");
            }

            if (! isset($entry['sha256']) || ! is_string($entry['sha256'])
                || preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1) {
                throw new RuntimeException("manifest.tables[{$index}].sha256 harus 64 hex lowercase.");
            }

            $entries[$name] = $entry;
            $totalRows += $entry['rows'];
        }

        $missing = array_values(array_diff(self::TABLES, array_keys($entries)));
        $unknown = array_values(array_diff(array_keys($entries), self::TABLES));

        if ($missing !== []) {
            throw new RuntimeException('manifest kehilangan tabel: '.implode(', ', $missing).'.');
        }

        if ($unknown !== []) {
            throw new RuntimeException('manifest memuat tabel tak dikenal: '.implode(', ', $unknown).'.');
        }

        if (! isset($manifest['counts']) || ! is_array($manifest['counts']) || array_is_list($manifest['counts'])) {
            throw new RuntimeException('manifest.counts harus objek nama tabel => jumlah baris.');
        }

        foreach ($entries as $name => $entry) {
            if (($manifest['counts'][$name] ?? null) !== $entry['rows']) {
                throw new RuntimeException("manifest.counts.{$name} tidak cocok dengan entri tabel.");
            }
        }

        if (count($manifest['counts']) !== count(self::TABLES)) {
            throw new RuntimeException('manifest.counts harus memuat semua tabel.');
        }

        if (! isset($manifest['total_rows']) || $manifest['total_rows'] !== $totalRows) {
            throw new RuntimeException('manifest.total_rows tidak cocok dengan jumlah baris tabel.');
        }

        if (! isset($manifest['files']) || ! is_array($manifest['files']) || ! array_is_list($manifest['files'])) {
            throw new RuntimeException('manifest.files harus daftar file.');
        }

        $expectedFiles = [];

        foreach ($entries as $entry) {
            $expectedFiles[$entry['file']] = [
                'path' => $entry['file'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
            ];
        }

        foreach ($manifest['files'] as $index => $file) {
            if (! is_array($file) || array_is_list($file)) {
                throw new RuntimeException("manifest.files[{$index}] harus objek.");
            }

            $path = $file['path'] ?? null;

            if (! is_string($path) || ! isset($expectedFiles[$path])) {
                throw new RuntimeException("manifest.files[{$index}].path bukan file data yang terdaftar.");
            }

            if (($file['sha256'] ?? null) !== $expectedFiles[$path]['sha256']
                || ($file['bytes'] ?? null) !== $expectedFiles[$path]['bytes']) {
                throw new RuntimeException("manifest.files[{$index}] tidak cocok dengan entri tabel.");
            }

            unset($expectedFiles[$path]);
        }

        if ($expectedFiles !== []) {
            throw new RuntimeException('manifest.files kehilangan entri: '.implode(', ', array_keys($expectedFiles)).'.');
        }

        // Kontrak P2-08: manifest tidak boleh menyebut file gambar atau chart.
        if (preg_match('/\.(png|svg)\b|chart/i', self::encode($manifest)) === 1) {
            throw new RuntimeException('manifest memuat referensi gambar/chart; format export melarang file PNG/SVG/chart.');
        }
    }

    /**
     * Verifikasi checksum, ukuran, jumlah baris, dan bentuk setiap baris.
     * Tidak menulis ke database; aman untuk `--dry-run`.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{counts: array<string, int>, identities: array<string, array<string, true>>}
     */
    public static function inspect(string $directory, array $manifest): array
    {
        $directory = rtrim($directory, '/\\');
        $listed = [self::MANIFEST_FILE => true];

        foreach ($manifest['tables'] as $entry) {
            $listed[$entry['file']] = true;
        }

        self::assertNoUnexpectedFiles($directory, $listed);

        $counts = [];
        $identities = [];

        foreach ($manifest['tables'] as $entry) {
            $table = $entry['name'];
            $path = $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $entry['file']);

            if (! is_file($path)) {
                throw new RuntimeException("File data hilang: {$entry['file']}");
            }

            $bytes = filesize($path);

            if ($bytes === false || $bytes !== $entry['bytes']) {
                throw new RuntimeException(sprintf(
                    'Ukuran file %s tidak cocok: manifest=%d actual=%s.',
                    $entry['file'],
                    $entry['bytes'],
                    $bytes === false ? '?' : (string) $bytes,
                ));
            }

            $sha256 = hash_file('sha256', $path);

            if ($sha256 === false || ! hash_equals($entry['sha256'], strtolower($sha256))) {
                throw new RuntimeException(sprintf(
                    'Checksum %s tidak cocok: manifest=%s actual=%s.',
                    $entry['file'],
                    $entry['sha256'],
                    $sha256 === false ? '?' : strtolower($sha256),
                ));
            }

            $count = 0;

            foreach (self::records($path) as $record) {
                self::validateRecord($table, $record);
                $identity = self::identity($table, $record);

                if (isset($identities[$table][$identity])) {
                    throw new RuntimeException("Identitas ganda pada {$table}: {$identity}.");
                }

                $identities[$table][$identity] = true;
                $count++;
            }

            if ($count !== $entry['rows']) {
                throw new RuntimeException(sprintf(
                    'Jumlah baris %s tidak cocok: manifest=%d actual=%d.',
                    $entry['file'],
                    $entry['rows'],
                    $count,
                ));
            }

            $counts[$table] = $count;
        }

        return ['counts' => $counts, 'identities' => $identities];
    }

    /**
     * Stream baris JSONL satu file. Baris kosong atau JSON rusak langsung
     * melempar RuntimeException dengan nomor baris.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function records(string $path): Generator
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("File data tidak dapat dibaca: {$path}");
        }

        $lineNumber = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                $line = rtrim($line, "\r\n");

                if ($line === '') {
                    throw new RuntimeException("JSONL tidak valid di {$path} baris {$lineNumber}: baris kosong.");
                }

                try {
                    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new RuntimeException(
                        "JSONL tidak valid di {$path} baris {$lineNumber}: {$exception->getMessage()}",
                        0,
                        $exception,
                    );
                }

                if (! is_array($record) || array_is_list($record)) {
                    throw new RuntimeException("JSONL tidak valid di {$path} baris {$lineNumber}: record harus objek.");
                }

                $extra = array_diff(array_keys($record), ['public_id', 'data', 'refs']);

                if ($extra !== []) {
                    throw new RuntimeException(
                        "JSONL tidak valid di {$path} baris {$lineNumber}: key tak dikenal ".implode(', ', $extra).'.'
                    );
                }

                yield $record;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Validasi satu record JSONL terhadap kontrak tabel.
     *
     * @param  array<string, mixed>  $record
     */
    public static function validateRecord(string $table, array $record): void
    {
        $data = $record['data'] ?? null;

        if (! is_array($data) || $data === [] || array_is_list($data)) {
            throw new RuntimeException("Record {$table} harus memiliki objek data yang tidak kosong.");
        }

        if (array_key_exists('id', $data) || array_key_exists('public_id', $data)) {
            throw new RuntimeException("Record {$table}.data tidak boleh memuat id/public_id.");
        }

        $hasPublicId = in_array($table, PublicId::TABLES, true);

        if ($hasPublicId) {
            if (! isset($record['public_id']) || ! is_string($record['public_id']) || ! PublicId::isValid($record['public_id'])) {
                throw new RuntimeException("Record {$table} wajib memiliki public_id UUID.");
            }
        } elseif (array_key_exists('public_id', $record)) {
            throw new RuntimeException("Record {$table} tidak boleh memiliki public_id.");
        }

        if ($table === 'cafe_tables' && (! isset($data['table_number']) || ! is_int($data['table_number']))) {
            throw new RuntimeException('Record cafe_tables wajib memiliki data.table_number integer.');
        }

        if ($table === 'app_settings' && (! isset($data['key']) || ! is_string($data['key']) || $data['key'] === '')) {
            throw new RuntimeException('Record app_settings wajib memiliki data.key.');
        }

        $jsonColumns = self::JSON_COLUMNS[$table] ?? [];

        foreach ($data as $column => $value) {
            if (! is_string($column) || $column === '') {
                throw new RuntimeException("Record {$table} memiliki kolom tanpa nama.");
            }

            if (in_array($column, $jsonColumns, true)) {
                if ($value !== null && ! is_array($value)) {
                    throw new RuntimeException("Kolom {$table}.{$column} harus objek/array JSON atau null.");
                }

                continue;
            }

            if (is_array($value)) {
                throw new RuntimeException("Kolom {$table}.{$column} tidak boleh objek/array.");
            }
        }

        $expectedRefs = self::REFERENCES[$table] ?? [];
        $refs = $record['refs'] ?? [];

        if (! is_array($refs) || ($refs !== [] && array_is_list($refs))) {
            throw new RuntimeException("Record {$table}.refs harus objek.");
        }

        $extraRefs = array_diff(array_keys($refs), array_keys($expectedRefs));

        if ($extraRefs !== []) {
            throw new RuntimeException("Record {$table}.refs memuat kolom tak dikenal: ".implode(', ', $extraRefs).'.');
        }

        foreach ($expectedRefs as $column => $refTable) {
            if (! array_key_exists($column, $data)) {
                throw new RuntimeException("Record {$table} kehilangan kolom foreign key {$column}.");
            }

            $value = $data[$column];
            $ref = $refs[$column] ?? null;

            if ($value === null) {
                if ($ref !== null) {
                    throw new RuntimeException("Record {$table}.refs.{$column} harus null saat kolomnya null.");
                }

                continue;
            }

            if (! is_array($ref) || array_is_list($ref) || ($ref['table'] ?? null) !== $refTable) {
                throw new RuntimeException("Record {$table}.refs.{$column} harus menunjuk tabel {$refTable}.");
            }

            if ($refTable === 'cafe_tables') {
                if (! array_key_exists('table_number', $ref) || ! is_int($ref['table_number'])) {
                    throw new RuntimeException("Record {$table}.refs.{$column}.table_number harus integer.");
                }

                if (array_diff(array_keys($ref), ['table', 'table_number']) !== []) {
                    throw new RuntimeException("Record {$table}.refs.{$column} memiliki key tak dikenal.");
                }

                continue;
            }

            if (! isset($ref['public_id']) || ! is_string($ref['public_id']) || ! PublicId::isValid($ref['public_id'])) {
                throw new RuntimeException("Record {$table}.refs.{$column}.public_id harus UUID.");
            }

            if (array_diff(array_keys($ref), ['table', 'public_id']) !== []) {
                throw new RuntimeException("Record {$table}.refs.{$column} memiliki key tak dikenal.");
            }
        }
    }

    /**
     * Identitas satu record untuk deteksi duplikat dan guard target non-kosong.
     *
     * @param  array<string, mixed>  $record
     */
    public static function identity(string $table, array $record): string
    {
        if (in_array($table, PublicId::TABLES, true)) {
            return 'public_id:'.$record['public_id'];
        }

        $data = $record['data'];

        return match ($table) {
            'cafe_tables' => 'table_number:'.self::encode($data['table_number'] ?? null),
            'app_settings' => 'key:'.$data['key'],
            'menu_ingredients' => 'pair:'.($record['refs']['menu_id']['public_id'] ?? '?')
                .'|'.($record['refs']['ingredient_id']['public_id'] ?? '?'),
            default => throw new RuntimeException("Tabel {$table} tidak memiliki identitas export."),
        };
    }

    private static function manifestPath(string $directory): string
    {
        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.self::MANIFEST_FILE;
    }

    /**
     * Tolak file yang tidak tercatat di manifest, termasuk gambar chart yang
     * mungkin terselip ke direktori export.
     *
     * @param  array<string, true>  $listed
     */
    private static function assertNoUnexpectedFiles(string $directory, array $listed): void
    {
        if (! is_dir($directory)) {
            throw new RuntimeException("Direktori export tidak ditemukan: {$directory}");
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        $prefix = rtrim($directory, '/\\').DIRECTORY_SEPARATOR;

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($prefix)));

            if (! isset($listed[$relative])) {
                throw new RuntimeException("File tidak terdaftar di manifest: {$relative}");
            }
        }
    }
}
