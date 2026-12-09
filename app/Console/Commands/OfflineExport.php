<?php

namespace App\Console\Commands;

use App\Profiles\Profile;
use App\Support\BackupCipher;
use App\Support\BackupCipherWriter;
use App\Support\Manifest;
use App\Support\PublicId;
use App\Support\TerminalIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Export data bisnis ke manifest + JSONL berversi (P2-08 v1 CLI).
 *
 * Format sengaja bukan dump SQLite mentah: setiap tabel menjadi satu file
 * JSONL dengan `public_id` dan referensi foreign key berbasis identitas
 * publik. Tidak ada file gambar/chart yang ditulis; chart data mining tetap
 * berupa chart spec JSON di payload v2 `datamining_runs`.
 *
 * Sejak P7-07 bundle dienkripsi secara default dengan libsodium secretstream
 * (ext-sodium, tanpa binary age/gpg). Plaintext JSONL hanya ditulis bila
 * `--no-encrypt` diberikan eksplisit untuk debugging lokal. Kunci berasal
 * dari env `MINEPOS_BACKUP_KEY` atau `--key-file`, tidak pernah ikut bundle.
 *
 * Export berjalan dalam satu transaksi baca agar snapshot antar tabel
 * konsisten. Manifest ditulis terakhir dan secara atomik, sehingga direktori
 * tanpa manifest tidak pernah dianggap export yang valid.
 */
class OfflineExport extends Command
{
    private const CHUNK_SIZE = 500;

    protected $signature = 'offline:export
        {--output= : Direktori tujuan manifest dan data/*.jsonl}
        {--key-file= : File kunci 32 byte (hex/base64/raw) di luar direktori export}';

    protected $description = 'Export data bisnis terenkripsi (libsodium secretstream) tanpa file gambar/chart';

    /**
     * Negatable option: default aktif, `--no-encrypt` untuk debugging lokal.
     */
    protected function configureDefaults(): void
    {
        $this->getDefinition()->addOption(new InputOption(
            'encrypt',
            null,
            InputOption::VALUE_NEGATABLE,
            'Enkripsi bundle dengan libsodium secretstream (default aktif; --no-encrypt hanya untuk debugging lokal)',
            true,
        ));
    }

    public function handle(): int
    {
        $output = $this->option('output');

        if (! is_string($output) || trim($output) === '') {
            $this->error('offline:export membutuhkan --output=<direktori>.');

            return self::FAILURE;
        }

        $encrypt = (bool) $this->option('encrypt');
        $keyFile = $this->option('key-file');
        $keyFile = is_string($keyFile) && trim($keyFile) !== '' ? trim($keyFile) : null;

        if (! $encrypt) {
            $this->warn(
                'PERINGATAN: Enkripsi DIMATIKAN (--no-encrypt). Bundle ditulis TANPA enkripsi '
                .'dan berisi data bisnis; hanya untuk debugging lokal, jangan dipindahkan keluar perangkat.'
            );
        }

        try {
            $result = $this->export(trim($output), $encrypt, $keyFile);
        } catch (Throwable $exception) {
            $this->error('offline:export gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        $rows = [];

        foreach ($result['tables'] as $entry) {
            $rows[] = [
                $entry['name'],
                $entry['rows'],
                $entry['bytes'],
                substr($entry['sha256'], 0, 16),
            ];
        }

        $this->table(['Table', 'Rows', 'Bytes', 'SHA-256 (prefix)'], $rows);
        $this->info(sprintf(
            'offline:export OK: %d tabel, %d baris -> %s',
            count($result['tables']),
            $result['total_rows'],
            $result['directory'],
        ));

        $manifestFile = $result['encrypted'] ? BackupCipher::ENCRYPTED_MANIFEST_FILE : Manifest::MANIFEST_FILE;
        $this->line('manifest='.$result['directory'].DIRECTORY_SEPARATOR.$manifestFile);
        $this->line($result['encrypted']
            ? 'encryption=secretstream-xchacha20poly1305'
            : 'encryption=disabled (--no-encrypt)');

        return self::SUCCESS;
    }

    /**
     * @return array{directory: string, tables: list<array{name: string, file: string, rows: int, sha256: string, bytes: int}>, total_rows: int, encrypted: bool}
     */
    private function export(string $output, bool $encrypt, ?string $keyFile): array
    {
        $directory = $this->prepareOutputDirectory($output);
        $dataDirectory = $directory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY;

        if (! is_dir($dataDirectory) && ! mkdir($dataDirectory, 0775, true) && ! is_dir($dataDirectory)) {
            throw new RuntimeException("Direktori data tidak dapat dibuat: {$dataDirectory}");
        }

        $key = $encrypt ? BackupCipher::resolveKey($keyFile, $directory) : null;

        return DB::transaction(function () use ($directory, $key): array {
            // Pastikan semua baris pada 14 tabel bisnis punya public_id;
            // tanpa itu identitas import tidak dapat dipertahankan.
            foreach (Manifest::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException("Tabel {$table} tidak ditemukan. Jalankan migrasi terlebih dahulu.");
                }

                if (in_array($table, PublicId::TABLES, true)) {
                    $nullCount = DB::table($table)->whereNull(PublicId::COLUMN)->count();

                    if ($nullCount > 0) {
                        throw new RuntimeException(
                            "Tabel {$table} memiliki {$nullCount} baris tanpa public_id. "
                            .'Jalankan `php artisan public_ids:backfill` terlebih dahulu.'
                        );
                    }
                }
            }

            $indexes = $this->referenceIndexes();
            $entries = [];

            foreach (Manifest::TABLES as $table) {
                $entries[] = $this->exportTable($directory, $table, $indexes, $key);
            }

            $profile = Profile::fromConfig();
            $deviceId = null;

            if ($profile->value === 'android') {
                $deviceId = DB::table('app_settings')
                    ->where('key', TerminalIdentity::DEVICE_ID_KEY)
                    ->value('value');
                $deviceId = is_string($deviceId) ? $deviceId : null;
            }

            $manifest = Manifest::build(
                $entries,
                Manifest::databaseSchemaVersion(),
                $profile->value,
                TerminalIdentity::code(),
                $deviceId,
                (string) config('app_meta.version', '1.0.0'),
                gmdate('Y-m-d\TH:i:s\Z'),
            );

            Manifest::validate($manifest);

            if ($key === null) {
                Manifest::write($directory, $manifest);
            } else {
                BackupCipher::writeEncryptedFile(
                    $directory.DIRECTORY_SEPARATOR.BackupCipher::ENCRYPTED_MANIFEST_FILE,
                    Manifest::encode($manifest, true)."\n",
                    $key,
                );
            }

            return [
                'directory' => $directory,
                'tables' => $entries,
                'total_rows' => (int) $manifest['total_rows'],
                'encrypted' => $key !== null,
            ];
        });
    }

    /**
     * @param  array<string, array<int|string, mixed>>  $indexes
     * @return array{name: string, file: string, rows: int, sha256: string, bytes: int}
     */
    private function exportTable(string $directory, string $table, array $indexes, ?string $key): array
    {
        $types = $this->columnTypes($table);
        $count = (int) DB::table($table)->count();
        $relative = Manifest::tableFile($table);
        $path = $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if ($key !== null) {
            $writer = new BackupCipherWriter($path.BackupCipher::ENCRYPTED_SUFFIX, $key);

            try {
                DB::table($table)->orderBy('id')->chunkById(self::CHUNK_SIZE, function ($rows) use ($table, $types, $indexes, $writer): void {
                    foreach ($rows as $row) {
                        $writer->write($this->recordLine($table, $row, $types, $indexes)."\n");
                    }
                });

                $sealed = $writer->close();
            } catch (Throwable $exception) {
                $writer->abort();

                throw $exception;
            }

            return [
                'name' => $table,
                'file' => $relative,
                'rows' => $count,
                'sha256' => $sealed['sha256'],
                'bytes' => $sealed['bytes'],
            ];
        }

        $temporary = $path.'.tmp';
        $handle = fopen($temporary, 'wb');

        if ($handle === false) {
            throw new RuntimeException("File data tidak dapat dibuat: {$temporary}");
        }

        try {
            DB::table($table)->orderBy('id')->chunkById(self::CHUNK_SIZE, function ($rows) use ($table, $types, $indexes, $handle): void {
                foreach ($rows as $row) {
                    $line = $this->recordLine($table, $row, $types, $indexes);

                    if (fwrite($handle, $line."\n") === false) {
                        throw new RuntimeException("Gagal menulis JSONL untuk tabel {$table}.");
                    }
                }
            });
        } finally {
            fclose($handle);
        }

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("File data tidak dapat dipindahkan ke: {$path}");
        }

        $bytes = filesize($path);
        $sha256 = hash_file('sha256', $path);

        if ($bytes === false || $sha256 === false) {
            throw new RuntimeException("Checksum file data gagal dihitung: {$relative}");
        }

        return [
            'name' => $table,
            'file' => $relative,
            'rows' => $count,
            'sha256' => strtolower($sha256),
            'bytes' => $bytes,
        ];
    }

    /**
     * @param  array<string, string>  $types
     * @param  array<string, array<int|string, mixed>>  $indexes
     */
    private function recordLine(string $table, object $row, array $types, array $indexes): string
    {
        $data = [];

        foreach ($types as $column => $type) {
            if ($column === 'id' || $column === PublicId::COLUMN) {
                continue;
            }

            $data[$column] = $this->canonicalValue($table, $column, $row->{$column} ?? null, $type);
        }

        $refs = [];

        foreach (Manifest::REFERENCES[$table] ?? [] as $column => $referenceTable) {
            $value = $row->{$column} ?? null;

            if ($value === null) {
                continue;
            }

            $identity = $indexes[$referenceTable][$value] ?? null;

            if ($referenceTable === 'cafe_tables') {
                if ($identity === null) {
                    throw new RuntimeException(
                        "Foreign key {$table}.{$column}={$value} tidak menemukan cafe_tables.table_number."
                    );
                }

                $refs[$column] = [
                    'table' => $referenceTable,
                    'table_number' => (int) $identity,
                ];

                continue;
            }

            if (! is_string($identity) || ! PublicId::isValid($identity)) {
                throw new RuntimeException(
                    "Foreign key {$table}.{$column}={$value} tidak menemukan public_id {$referenceTable} yang valid."
                );
            }

            $refs[$column] = [
                'table' => $referenceTable,
                'public_id' => $identity,
            ];
        }

        $record = [];

        if (in_array($table, PublicId::TABLES, true)) {
            $publicId = $row->{PublicId::COLUMN} ?? null;

            if (! is_string($publicId) || ! PublicId::isValid($publicId)) {
                throw new RuntimeException("Baris {$table} memiliki public_id tidak valid.");
            }

            $record['public_id'] = $publicId;
        }

        $record['data'] = $data;

        if ($refs !== []) {
            $record['refs'] = $refs;
        }

        return Manifest::encode($record);
    }

    private function canonicalValue(string $table, string $column, mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        if (in_array($column, Manifest::JSON_COLUMNS[$table] ?? [], true)) {
            if (is_array($value)) {
                return $value;
            }

            try {
                $decoded = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException(
                    "Kolom {$table}.{$column} bukan JSON valid: {$exception->getMessage()}",
                    0,
                    $exception,
                );
            }

            if (! is_array($decoded)) {
                throw new RuntimeException("Kolom {$table}.{$column} harus JSON objek/array.");
            }

            return $decoded;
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
     * @return array<string, string>
     */
    private function columnTypes(string $table): array
    {
        $types = [];

        foreach (Schema::getColumns($table) as $column) {
            $name = (string) ($column['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $types[$name] = strtolower((string) ($column['type_name'] ?? $column['type'] ?? ''));
        }

        return $types;
    }

    /**
     * Peta id sumber => identitas publik per tabel referensi. Peta ini hanya
     * dipakai untuk menulis `refs`; id sumber tidak pernah masuk ke file.
     *
     * @return array<string, array<int|string, mixed>>
     */
    private function referenceIndexes(): array
    {
        $indexes = [];

        foreach (Manifest::TABLES as $table) {
            $column = Manifest::referenceColumn($table);

            if ($column === null) {
                continue;
            }

            $indexes[$table] = DB::table($table)->pluck($column, 'id')->all();
        }

        return $indexes;
    }

    private function prepareOutputDirectory(string $output): string
    {
        $directory = rtrim($output, '/\\');

        if ($directory === '') {
            throw new RuntimeException('Direktori output tidak valid.');
        }

        if (file_exists($directory) && ! is_dir($directory)) {
            throw new RuntimeException("Path output bukan direktori: {$directory}");
        }

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Direktori output tidak dapat dibuat: {$directory}");
        }

        $entries = array_diff(scandir($directory) ?: [], ['.', '..']);

        if ($entries !== []) {
            throw new RuntimeException(
                "Direktori output tidak kosong: {$directory}. Gunakan direktori baru agar manifest dan file data tidak bercampur."
            );
        }

        return $directory;
    }
}
