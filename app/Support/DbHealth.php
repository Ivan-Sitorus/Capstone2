<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Pemeriksaan kesehatan SQLite/libSQL yang hanya membaca (read-only).
 *
 * Tidak ada operasi destruktif, VACUUM, checkpoint, atau migrasi di kelas ini.
 * Semua PRAGMA yang dijalankan bersifat pembacaan keadaan koneksi/database.
 */
final class DbHealth
{
    /**
     * Ambang WAL yang dianggap tidak sehat. SQLite melakukan checkpoint
     * otomatis jauh di bawah ambang ini; WAL yang lebih besar biasanya berarti
     * ada reader panjang atau checkpoint yang tertahan.
     */
    public const MAX_WAL_BYTES = 64 * 1024 * 1024;

    private const MIN_BUSY_TIMEOUT_MS = 1000;

    /** @var array<int, string> */
    private const SYNCHRONOUS_LEVELS = [
        0 => 'OFF',
        1 => 'NORMAL',
        2 => 'FULL',
        3 => 'EXTRA',
    ];

    public function __construct(private readonly Connection $connection) {}

    public function driver(): string
    {
        return $this->connection->getDriverName();
    }

    public function isSupportedDriver(): bool
    {
        return in_array($this->driver(), ['sqlite', 'libsql'], true);
    }

    public function databaseName(): string
    {
        return (string) $this->connection->getDatabaseName();
    }

    public function isMemoryDatabase(): bool
    {
        $database = $this->databaseName();

        return $database === ':memory:'
            || str_contains($database, 'mode=memory')
            || str_starts_with($database, 'file::memory:');
    }

    public function isFileDatabase(): bool
    {
        return $this->driver() === 'sqlite'
            && ! $this->isMemoryDatabase()
            && $this->databaseName() !== '';
    }

    /**
     * Jalankan seluruh pemeriksaan dan kembalikan laporan terstruktur.
     *
     * @return array{
     *     healthy: bool,
     *     driver: string,
     *     database: string,
     *     checks: list<array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}>
     * }
     */
    public function inspect(): array
    {
        if (! $this->isSupportedDriver()) {
            $checks = [
                $this->result(
                    'driver',
                    'fail',
                    sprintf('driver "%s" tidak didukung; db:doctor hanya memeriksa sqlite/libsql.', $this->driver()),
                    'Set DB_CONNECTION=sqlite untuk local/VPS/Android atau DB_CONNECTION=libsql untuk Turso; hapus driver pgsql/mysql dari runtime.',
                ),
            ];
        } else {
            $checks = [
                $this->result('driver', 'ok', $this->driver()),
                $this->checkForeignKeysEnabled(),
                $this->checkJournalMode(),
                $this->checkBusyTimeout(),
                $this->checkSynchronous(),
                $this->checkIntegrity(),
                $this->checkForeignKeyIntegrity(),
                $this->checkWalSize(),
            ];
        }

        $healthy = true;

        foreach ($checks as $check) {
            if ($check['status'] === 'fail') {
                $healthy = false;
                break;
            }
        }

        return [
            'healthy' => $healthy,
            'driver' => $this->driver(),
            'database' => $this->databaseName(),
            'checks' => $checks,
        ];
    }

    public function isHealthy(): bool
    {
        return $this->inspect()['healthy'];
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkForeignKeysEnabled(): array
    {
        try {
            $value = (int) $this->pragmaScalar('PRAGMA foreign_keys');
        } catch (Throwable $exception) {
            return $this->result(
                'foreign_keys',
                'fail',
                'tidak dapat dibaca: '.$exception->getMessage(),
                $this->remoteAction('Pastikan koneksi dapat menjalankan `PRAGMA foreign_keys;`.'),
            );
        }

        if ($value === 1) {
            return $this->result('foreign_keys', 'ok', '1 (enforcement aktif)');
        }

        return $this->result(
            'foreign_keys',
            'fail',
            $value.' (enforcement nonaktif)',
            'Set DB_FOREIGN_KEYS=true pada koneksi SQLite dan buka ulang koneksi/worker, lalu jalankan ulang db:doctor.',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkJournalMode(): array
    {
        if ($this->driver() === 'libsql') {
            return $this->result(
                'journal_mode',
                'skip',
                'dikelola remote libSQL; WAL lokal tidak berlaku (dilewati).',
            );
        }

        if ($this->isMemoryDatabase()) {
            return $this->result(
                'journal_mode',
                'skip',
                'database in-memory tidak mendukung WAL; pemeriksaan journal/WAL dilewati.',
            );
        }

        if (! $this->isFileDatabase()) {
            return $this->result(
                'journal_mode',
                'skip',
                'bukan database file SQLite; pemeriksaan journal dilewati.',
            );
        }

        try {
            $actual = strtolower((string) $this->pragmaScalar('PRAGMA journal_mode'));
        } catch (Throwable $exception) {
            return $this->result(
                'journal_mode',
                'fail',
                'tidak dapat dibaca: '.$exception->getMessage(),
                'Pastikan file database dapat dibuka; set DB_SQLITE_JOURNAL_MODE=WAL dan buka ulang koneksi.',
            );
        }

        if ($actual === 'wal') {
            return $this->result('journal_mode', 'ok', 'wal');
        }

        return $this->result(
            'journal_mode',
            'fail',
            $actual === '' ? '(tidak ada nilai)' : $actual,
            'Set DB_SQLITE_JOURNAL_MODE=WAL, buka ulang koneksi/worker, lalu jalankan ulang db:doctor. Pastikan file database berada di disk lokal (bukan network share).',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkBusyTimeout(): array
    {
        if ($this->driver() === 'libsql') {
            return $this->result(
                'busy_timeout',
                'skip',
                'dikelola remote libSQL; busy_timeout lokal tidak berlaku (dilewati).',
            );
        }

        $expected = max(self::MIN_BUSY_TIMEOUT_MS, (int) $this->connection->getConfig('busy_timeout', 0));

        try {
            $actual = (int) $this->pragmaScalar('PRAGMA busy_timeout');
        } catch (Throwable $exception) {
            return $this->result(
                'busy_timeout',
                'fail',
                'tidak dapat dibaca: '.$exception->getMessage(),
                'Set DB_SQLITE_BUSY_TIMEOUT minimal '.$expected.' lalu buka ulang koneksi/worker.',
            );
        }

        if ($actual >= $expected) {
            return $this->result('busy_timeout', 'ok', $actual.' ms');
        }

        return $this->result(
            'busy_timeout',
            'fail',
            $actual.' ms (minimal '.$expected.' ms)',
            'Set DB_SQLITE_BUSY_TIMEOUT minimal '.$expected.' (disarankan 5000) lalu buka ulang koneksi/worker.',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkSynchronous(): array
    {
        if ($this->driver() === 'libsql') {
            return $this->result(
                'synchronous',
                'skip',
                'dikelola remote libSQL; synchronous lokal tidak berlaku (dilewati).',
            );
        }

        try {
            $actual = (int) $this->pragmaScalar('PRAGMA synchronous');
        } catch (Throwable $exception) {
            return $this->result(
                'synchronous',
                'fail',
                'tidak dapat dibaca: '.$exception->getMessage(),
                'Set DB_SQLITE_SYNCHRONOUS=NORMAL lalu buka ulang koneksi/worker.',
            );
        }

        $configured = strtoupper((string) $this->connection->getConfig('synchronous', 'NORMAL'));
        $expected = in_array($configured, self::SYNCHRONOUS_LEVELS, true) ? $configured : 'NORMAL';
        $actualLevel = self::SYNCHRONOUS_LEVELS[$actual] ?? null;

        if ($actualLevel === $expected) {
            return $this->result('synchronous', 'ok', $actualLevel.' ('.$actual.')');
        }

        return $this->result(
            'synchronous',
            'fail',
            ($actualLevel ?? 'tidak dikenal').' ('.$actual.'), diharapkan '.$expected,
            'Set DB_SQLITE_SYNCHRONOUS='.$expected.' lalu buka ulang koneksi/worker.',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkIntegrity(): array
    {
        try {
            $rows = $this->connection->select('PRAGMA integrity_check');
        } catch (Throwable $exception) {
            return $this->result(
                'integrity_check',
                'fail',
                'tidak dapat dijalankan: '.$exception->getMessage(),
                $this->remoteAction('Jalankan `PRAGMA integrity_check;` pada database dan periksa file/backup.'),
            );
        }

        $messages = [];

        foreach ($rows as $row) {
            $values = array_values((array) $row);
            $message = isset($values[0]) ? trim((string) $values[0]) : '';

            if ($message !== '') {
                $messages[] = $message;
            }
        }

        if (count($messages) === 1 && strtolower($messages[0]) === 'ok') {
            return $this->result('integrity_check', 'ok', 'ok');
        }

        $detail = $messages === []
            ? 'tidak ada hasil dari integrity_check'
            : implode('; ', array_slice($messages, 0, 5));

        return $this->result(
            'integrity_check',
            'fail',
            $detail,
            'Jangan lanjutkan operasi tulis. Backup file database, lalu restore dari backup terakhir yang lolos `PRAGMA integrity_check` dan `PRAGMA foreign_key_check`.',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkForeignKeyIntegrity(): array
    {
        try {
            $rows = $this->connection->select('PRAGMA foreign_key_check');
        } catch (Throwable $exception) {
            return $this->result(
                'foreign_key_check',
                'fail',
                'tidak dapat dijalankan: '.$exception->getMessage(),
                $this->remoteAction('Jalankan `PRAGMA foreign_key_check;` pada database dan periksa baris yatim.'),
            );
        }

        if ($rows === []) {
            return $this->result('foreign_key_check', 'ok', 'tidak ada pelanggaran');
        }

        $tables = [];

        foreach ($rows as $row) {
            $table = (string) (((array) $row)['table'] ?? 'tidak diketahui');
            $tables[$table] = true;
        }

        return $this->result(
            'foreign_key_check',
            'fail',
            count($rows).' pelanggaran pada tabel: '.implode(', ', array_keys($tables)),
            'Backup database, perbaiki/hapus baris yatim tanpa mematikan foreign key, lalu pastikan `PRAGMA foreign_key_check` kosong sebelum deploy.',
        );
    }

    /**
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    public function checkWalSize(): array
    {
        if ($this->driver() === 'libsql') {
            return $this->result(
                'wal_size',
                'skip',
                'libSQL remote tidak memakai file WAL lokal (dilewati).',
            );
        }

        if (! $this->isFileDatabase()) {
            return $this->result(
                'wal_size',
                'skip',
                'WAL hanya berlaku untuk database file SQLite; in-memory tidak punya file WAL (dilewati).',
            );
        }

        $walPath = $this->databasePath().'-wal';

        if (! is_file($walPath)) {
            return $this->result('wal_size', 'ok', '0 B (tidak ada file WAL)');
        }

        $size = filesize($walPath);

        if ($size === false) {
            return $this->result(
                'wal_size',
                'fail',
                'tidak dapat membaca ukuran '.$walPath,
                'Periksa permission file database dan jalankan ulang db:doctor.',
            );
        }

        if ($size > self::MAX_WAL_BYTES) {
            return $this->result(
                'wal_size',
                'fail',
                $this->formatBytes($size).' (batas '.$this->formatBytes(self::MAX_WAL_BYTES).')',
                'Backup database, hentikan reader/transaksi panjang, lalu jalankan `PRAGMA wal_checkpoint(TRUNCATE);` saat sepi. Jangan hapus file WAL manual.',
            );
        }

        return $this->result(
            'wal_size',
            'ok',
            $this->formatBytes($size).' (batas '.$this->formatBytes(self::MAX_WAL_BYTES).')',
        );
    }

    private function databasePath(): string
    {
        $database = $this->databaseName();

        if ($database === '' || str_starts_with($database, 'file:')) {
            return $database;
        }

        $realPath = realpath($database);

        return $realPath === false ? $database : $realPath;
    }

    private function pragmaScalar(string $sql): mixed
    {
        $rows = $this->connection->select($sql);

        if ($rows === []) {
            return null;
        }

        $row = array_values((array) $rows[0]);

        return $row[0] ?? null;
    }

    private function remoteAction(string $sqliteAction): string
    {
        if ($this->driver() !== 'libsql') {
            return $sqliteAction;
        }

        return 'Jalankan pemeriksaan yang sama dengan `turso db shell <database> "PRAGMA ...;"`; '.$sqliteAction;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, '.', '').' MiB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1, '.', '').' KiB';
        }

        return $bytes.' B';
    }

    /**
     * @param  'ok'|'fail'|'skip'  $status
     * @return array{name: string, status: 'ok'|'fail'|'skip', message: string, action: ?string}
     */
    private function result(string $name, string $status, string $message, ?string $action = null): array
    {
        return [
            'name' => $name,
            'status' => $status,
            'message' => $message,
            'action' => $action,
        ];
    }
}
