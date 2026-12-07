<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use JsonException;
use PDO;
use Pdo\Sqlite as SqlitePdo;
use PDOException;
use RuntimeException;

/**
 * Verifikasi read-only backup SQLite yang dihasilkan scripts/backup-sqlite.sh.
 *
 * Kontrak P5-09:
 * - checksum: --checksum, lalu <backup>.sha256, lalu sha256 di manifest;
 * - ukuran > 0 dan cocok dengan manifest `bytes`;
 * - PRAGMA integrity_check == ok;
 * - PRAGMA foreign_key_check tidak menghasilkan baris;
 * - row count tiap tabel sama dengan manifest `tables`/`total_rows`;
 * - umur backup dari manifest `created_at` tidak melewati --max-age jam.
 *
 * Backup dibuka dengan flag read-only + PRAGMA query_only, sehingga command
 * tidak pernah menulis ke backup maupun ke database aktif. Backup terenkripsi
 * (.age/.gpg) harus didekripsi ke salinan sementara lebih dahulu karena
 * integrity_check tidak bisa dijalankan pada ciphertext.
 *
 * Exit code 0 hanya bila semua pemeriksaan lulus; selain itu 1 dengan pesan
 * ALERT yang menyebutkan tindakan berikutnya.
 */
class BackupVerify extends Command
{
    public const DEFAULT_MAX_AGE_HOURS = 26;

    public const FUTURE_SKEW_SECONDS = 300;

    protected $signature = 'backup:verify
        {backup? : Backup artifact (alternatif dari --path)}
        {--path= : Backup artifact yang diverifikasi (default: backup terbaru di --dir)}
        {--dir= : Direktori backup saat --path kosong (default: BACKUP_DIR atau storage/backups)}
        {--max-age='.self::DEFAULT_MAX_AGE_HOURS.' : Umur maksimum backup dalam jam; 0 menonaktifkan cek umur}
        {--checksum= : SHA-256 yang diharapkan (default: <path>.sha256, lalu manifest)}
        {--manifest= : Path manifest (default: <path>.manifest.json)}';

    protected $description = 'Verifikasi read-only backup SQLite: checksum, ukuran, integrity, FK, row count, umur';

    public function handle(): int
    {
        try {
            $result = $this->verify();
        } catch (RuntimeException $exception) {
            fwrite(STDERR, 'ALERT: backup verification failed: '.$exception->getMessage().PHP_EOL);
            fwrite(
                STDERR,
                'Action: do not delete or restore this backup. Keep the last known-good copy, '
                .'take a fresh backup, and follow docker/monitoring/RUNBOOK.md (Backup section).'.PHP_EOL,
            );

            return self::FAILURE;
        }

        $this->info('backup:verify OK');
        $this->line('path='.$result['path']);
        $this->line('manifest='.$result['manifest']);
        $this->line('bytes='.$result['bytes']);
        $this->line('sha256='.$result['sha256']);
        $this->line('checksum=ok source='.$result['checksum_source']);
        $this->line(sprintf(
            'age_hours=%.2f max_age_hours=%s',
            $result['age_hours'],
            $result['max_age_hours'] === 0 ? 'disabled' : (string) $result['max_age_hours'],
        ));
        $this->line(sprintf(
            'integrity=ok foreign_keys=0 tables=%d rows=%d',
            $result['tables'],
            $result['rows'],
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{
     *     path: string,
     *     manifest: string,
     *     bytes: int,
     *     sha256: string,
     *     checksum_source: string,
     *     age_hours: float,
     *     max_age_hours: int,
     *     tables: int,
     *     rows: int
     * }
     */
    private function verify(): array
    {
        $maxAgeHours = $this->maxAgeHours();
        $path = $this->resolveBackupPath();

        if (! file_exists($path)) {
            throw new RuntimeException(
                "backup not found: {$path}. Action: run scripts/backup-sqlite.sh and check the host cron/systemd timer."
            );
        }

        if (! is_file($path)) {
            throw new RuntimeException("backup path is not a regular file: {$path}");
        }

        if (! is_readable($path)) {
            throw new RuntimeException("backup is not readable: {$path}. Action: check ownership/permissions of the backup directory.");
        }

        $bytes = filesize($path);

        if ($bytes === false) {
            throw new RuntimeException("could not read backup size: {$path}");
        }

        if ($bytes <= 0) {
            throw new RuntimeException(
                "backup is empty (0 bytes): {$path}. Action: do not use it; take a fresh backup and investigate the backup job."
            );
        }

        if (preg_match('/\.(age|gpg)$/i', $path) === 1) {
            throw new RuntimeException(
                "backup is encrypted ({$path}); integrity_check requires plaintext. "
                .'Action: decrypt a temporary copy (see scripts/restore-sqlite.sh) and verify that copy; never overwrite the active DB.'
            );
        }

        $manifestPath = $this->manifestPath($path);
        $manifest = $this->readManifest($manifestPath);

        $this->assertManifest($manifest, $path, $bytes);
        $manifestSha = strtolower((string) $manifest['sha256']);

        [$expectedSha, $checksumSource] = $this->expectedChecksum($path, $manifestSha);

        $actualSha = hash_file('sha256', $path);

        if ($actualSha === false) {
            throw new RuntimeException("could not hash backup: {$path}");
        }

        $actualSha = strtolower($actualSha);

        if (! hash_equals($expectedSha, $actualSha)) {
            throw new RuntimeException(sprintf(
                'checksum mismatch (%s): expected=%s actual=%s. '
                .'Action: do not restore this file; use the previous known-good backup and investigate storage.',
                $checksumSource,
                $expectedSha,
                $actualSha,
            ));
        }

        $createdAt = $this->manifestCreatedAt($manifest);
        $ageSeconds = $this->assertNotTooOld($createdAt, $maxAgeHours, $path);

        $tableCounts = $this->inspectDatabase($path);

        $this->assertRowCounts($manifest, $tableCounts);

        return [
            'path' => $path,
            'manifest' => $manifestPath,
            'bytes' => $bytes,
            'sha256' => $actualSha,
            'checksum_source' => $checksumSource,
            'age_hours' => round($ageSeconds / 3600, 2),
            'max_age_hours' => $maxAgeHours,
            'tables' => count($tableCounts),
            'rows' => array_sum($tableCounts),
        ];
    }

    private function maxAgeHours(): int
    {
        $raw = $this->option('max-age');

        if (! is_string($raw) || preg_match('/^\d+$/', $raw) !== 1) {
            throw new RuntimeException('--max-age harus berupa bilangan bulat jam >= 0 (0 menonaktifkan cek umur).');
        }

        return (int) $raw;
    }

    private function resolveBackupPath(): string
    {
        $path = $this->option('path');
        $argument = $this->argument('backup');

        if (is_string($argument) && $argument !== '') {
            if (is_string($path) && $path !== '') {
                throw new RuntimeException('berikan path backup lewat --path atau argumen posisional, jangan keduanya.');
            }

            return $argument;
        }

        if (is_string($path) && $path !== '') {
            return $path;
        }

        $dir = $this->option('dir');

        if (! is_string($dir) || $dir === '') {
            $envDir = getenv('BACKUP_DIR');
            $dir = is_string($envDir) && $envDir !== '' ? $envDir : storage_path('backups');
        }

        if (! is_dir($dir)) {
            throw new RuntimeException(
                "backup directory not found: {$dir}. Action: run scripts/backup-sqlite.sh with BACKUP_DIR pointing at the backup mount."
            );
        }

        $newest = null;
        $newestMtime = -1;

        foreach (['sqlite-*.sqlite', 'sqlite-*.sqlite.age', 'sqlite-*.sqlite.gpg'] as $pattern) {
            foreach (glob(rtrim($dir, '/\\').'/'.$pattern) ?: [] as $candidate) {
                if (! is_file($candidate)) {
                    continue;
                }

                $mtime = filemtime($candidate);

                if ($mtime === false) {
                    continue;
                }

                if ($mtime > $newestMtime || ($mtime === $newestMtime && $newest !== null && strcmp($candidate, $newest) > 0)) {
                    $newest = $candidate;
                    $newestMtime = $mtime;
                }
            }
        }

        if ($newest === null) {
            throw new RuntimeException(
                "no backup found in {$dir}. Action: run scripts/backup-sqlite.sh and check the host cron/systemd timer."
            );
        }

        return $newest;
    }

    private function manifestPath(string $path): string
    {
        $manifest = $this->option('manifest');

        if (is_string($manifest) && $manifest !== '') {
            return $manifest;
        }

        return $path.'.manifest.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $manifestPath): array
    {
        if (! file_exists($manifestPath)) {
            throw new RuntimeException(
                "manifest not found: {$manifestPath}. Action: create backups with scripts/backup-sqlite.sh "
                .'or pass --manifest=<file>; row counts cannot be verified without it.'
            );
        }

        $raw = file_get_contents($manifestPath);

        if ($raw === false) {
            throw new RuntimeException("could not read manifest: {$manifestPath}");
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("manifest is not valid JSON: {$manifestPath} ({$exception->getMessage()})");
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("manifest must be a JSON object: {$manifestPath}");
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertManifest(array $manifest, string $path, int $bytes): void
    {
        if (($manifest['manifest_version'] ?? null) !== 1) {
            throw new RuntimeException('unsupported manifest_version (expected 1) in '.$path.'.manifest.json');
        }

        if (($manifest['integrity_check'] ?? null) !== 'ok') {
            throw new RuntimeException(
                'manifest records integrity_check='.var_export($manifest['integrity_check'] ?? null, true)
                .'; the backup was already unhealthy when it was written.'
            );
        }

        if (! isset($manifest['foreign_key_violations']) || (int) $manifest['foreign_key_violations'] !== 0) {
            throw new RuntimeException('manifest records foreign_key_violations != 0; the backup was already unhealthy when it was written.');
        }

        $encryption = $manifest['encryption'] ?? 'none';

        if (! is_string($encryption) || ! in_array($encryption, ['none', 'age', 'gpg'], true)) {
            throw new RuntimeException('manifest has an unknown encryption value.');
        }

        if ($encryption !== 'none') {
            throw new RuntimeException(
                "manifest says the backup is {$encryption}-encrypted; decrypt a temporary copy and verify that copy."
            );
        }

        $sha = $manifest['sha256'] ?? null;

        if (! is_string($sha) || preg_match('/^[0-9a-fA-F]{64}$/', $sha) !== 1) {
            throw new RuntimeException('manifest has no valid SHA-256 digest.');
        }

        $manifestBytes = $manifest['bytes'] ?? null;

        if (! is_int($manifestBytes) && ! (is_string($manifestBytes) && preg_match('/^\d+$/', $manifestBytes) === 1)) {
            throw new RuntimeException('manifest has no valid bytes value.');
        }

        if ((int) $manifestBytes !== $bytes) {
            throw new RuntimeException(sprintf(
                'size mismatch: manifest=%d bytes actual=%d bytes. Action: do not restore this file; investigate storage.',
                (int) $manifestBytes,
                $bytes,
            ));
        }

        $tables = $manifest['tables'] ?? null;

        if (! is_array($tables)) {
            throw new RuntimeException('manifest has no usable tables map.');
        }

        if ($tables === []) {
            throw new RuntimeException('manifest has no tables; refusing to verify an empty database backup.');
        }

        foreach ($tables as $table => $count) {
            if (! is_string($table) || $table === '') {
                throw new RuntimeException('manifest contains an invalid table name.');
            }

            if (! is_int($count) && ! (is_string($count) && preg_match('/^\d+$/', $count) === 1)) {
                throw new RuntimeException("manifest row count for {$table} is not a non-negative integer.");
            }
        }

        $totalRows = $manifest['total_rows'] ?? null;

        if (! is_int($totalRows) && ! (is_string($totalRows) && preg_match('/^\d+$/', $totalRows) === 1)) {
            throw new RuntimeException('manifest has no valid total_rows value.');
        }

        $createdAt = $manifest['created_at'] ?? null;

        if (! is_string($createdAt) || preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
            $createdAt,
        ) !== 1) {
            throw new RuntimeException('manifest has no valid ISO-8601 created_at timestamp.');
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function expectedChecksum(string $path, string $manifestSha): array
    {
        $optionChecksum = $this->option('checksum');
        $optionChecksum = is_string($optionChecksum) ? strtolower(trim($optionChecksum)) : '';

        if ($optionChecksum !== '' && preg_match('/^[0-9a-f]{64}$/', $optionChecksum) !== 1) {
            throw new RuntimeException('--checksum harus berupa SHA-256 hex 64 karakter.');
        }

        $sidecarPath = $path.'.sha256';
        $sidecarChecksum = null;

        if (file_exists($sidecarPath)) {
            $raw = file_get_contents($sidecarPath);

            if ($raw === false) {
                throw new RuntimeException("could not read checksum sidecar: {$sidecarPath}");
            }

            $parts = preg_split('/\s+/', trim($raw)) ?: [];
            $first = $parts[0] ?? '';

            if (preg_match('/^[0-9a-fA-F]{64}$/', $first) !== 1) {
                throw new RuntimeException("checksum sidecar is malformed: {$sidecarPath}");
            }

            $sidecarChecksum = strtolower($first);
        }

        if ($sidecarChecksum !== null && $sidecarChecksum !== $manifestSha) {
            throw new RuntimeException(
                'checksum sidecar and manifest disagree. Action: treat the backup as unverified; investigate storage.'
            );
        }

        if ($optionChecksum !== '') {
            if ($optionChecksum !== $manifestSha) {
                throw new RuntimeException(
                    '--checksum and manifest disagree. Action: treat the backup as unverified; investigate storage.'
                );
            }

            return [$optionChecksum, '--checksum'];
        }

        if ($sidecarChecksum !== null) {
            return [$sidecarChecksum, 'sidecar'];
        }

        return [$manifestSha, 'manifest'];
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function manifestCreatedAt(array $manifest): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable((string) $manifest['created_at'], new DateTimeZone('UTC'));
        } catch (\Exception $exception) {
            throw new RuntimeException('manifest created_at could not be parsed: '.$exception->getMessage());
        }
    }

    private function assertNotTooOld(DateTimeImmutable $createdAt, int $maxAgeHours, string $path): int
    {
        $now = time();
        $createdAge = $now - $createdAt->getTimestamp();

        if ($createdAge < -self::FUTURE_SKEW_SECONDS) {
            throw new RuntimeException(
                "manifest created_at is in the future ({$createdAt->format('Y-m-d\TH:i:s\Z')}); check clock skew on the backup host."
            );
        }

        // P5-07 monitors backup age from the artifact mtime. Use the older of
        // mtime and manifest created_at so a stale file cannot pass just
        // because one of the two timestamps was refreshed by a copy.
        $mtime = filemtime($path);
        $mtimeAge = $mtime === false ? $createdAge : $now - $mtime;
        $ageSeconds = max(0, $createdAge, $mtimeAge);

        if ($maxAgeHours === 0) {
            return $ageSeconds;
        }

        if ($ageSeconds > $maxAgeHours * 3600) {
            throw new RuntimeException(sprintf(
                'backup is too old: %s (%.1f hours) exceeds max-age=%d hours (%s). '
                .'Action: take a fresh backup now and check the host cron/systemd timer.',
                $path,
                $ageSeconds / 3600,
                $maxAgeHours,
                $createdAt->format('Y-m-d\TH:i:s\Z'),
            ));
        }

        return $ageSeconds;
    }

    /**
     * @return array<string, int>
     */
    private function inspectDatabase(string $path): array
    {
        $header = file_get_contents($path, false, null, 0, 16);

        if ($header !== "SQLite format 3\0") {
            throw new RuntimeException(
                "not a SQLite database (bad header): {$path}. Action: do not restore this file; investigate the backup job."
            );
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ];

        // PHP 8.4+ exposes driver-specific constants on Pdo\Sqlite. Using the
        // subclass constants avoids the deprecation of the legacy PDO ones.
        if (defined(SqlitePdo::class.'::ATTR_OPEN_FLAGS') && defined(SqlitePdo::class.'::OPEN_READONLY')) {
            $options[constant(SqlitePdo::class.'::ATTR_OPEN_FLAGS')] = constant(SqlitePdo::class.'::OPEN_READONLY');
        }

        try {
            $pdo = new PDO('sqlite:'.$path, null, null, $options);
            $pdo->exec('PRAGMA query_only = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        } catch (PDOException $exception) {
            throw new RuntimeException("cannot open backup read-only: {$path} ({$exception->getMessage()})");
        }

        try {
            $integrity = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $exception) {
            throw new RuntimeException("integrity_check could not run: {$exception->getMessage()}");
        }

        if ($integrity !== ['ok']) {
            $details = implode(' | ', array_slice(array_map('strval', $integrity), 0, 5));

            throw new RuntimeException(
                "integrity_check failed: {$details}. Action: do not restore this file; use the previous known-good backup."
            );
        }

        try {
            $violations = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
        } catch (PDOException $exception) {
            throw new RuntimeException("foreign_key_check could not run: {$exception->getMessage()}");
        }

        if ($violations !== []) {
            $first = $violations[0];

            throw new RuntimeException(sprintf(
                'foreign_key_check failed: %d violation(s); first: table=%s rowid=%s parent=%s. '
                .'Action: do not restore this file; the backup is internally inconsistent.',
                count($violations),
                (string) ($first[0] ?? '?'),
                (string) ($first[1] ?? '?'),
                (string) ($first[2] ?? '?'),
            ));
        }

        try {
            $names = $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN);

            $counts = [];

            foreach ($names as $name) {
                $name = (string) $name;
                $quoted = '"'.str_replace('"', '""', $name).'"';
                $counts[$name] = (int) $pdo->query('SELECT COUNT(*) FROM '.$quoted)->fetchColumn();
            }
        } catch (PDOException $exception) {
            throw new RuntimeException("could not count backup rows: {$exception->getMessage()}");
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, int>  $tableCounts
     */
    private function assertRowCounts(array $manifest, array $tableCounts): void
    {
        /** @var array<string, int> $expected */
        $expected = [];

        foreach ((array) $manifest['tables'] as $table => $count) {
            $expected[(string) $table] = (int) $count;
        }

        $expectedNames = array_keys($expected);
        $actualNames = array_keys($tableCounts);
        sort($expectedNames);
        sort($actualNames);

        $missing = array_values(array_diff($expectedNames, $actualNames));
        $unexpected = array_values(array_diff($actualNames, $expectedNames));

        if ($missing !== []) {
            throw new RuntimeException('manifest tables missing from backup: '.implode(', ', $missing));
        }

        if ($unexpected !== []) {
            throw new RuntimeException('backup has tables not recorded in manifest: '.implode(', ', $unexpected));
        }

        $mismatches = [];

        foreach ($expected as $table => $count) {
            if (($tableCounts[$table] ?? null) !== $count) {
                $mismatches[] = sprintf(
                    '%s manifest=%d actual=%d',
                    $table,
                    $count,
                    (int) ($tableCounts[$table] ?? 0),
                );
            }
        }

        if ($mismatches !== []) {
            throw new RuntimeException(
                'row count mismatch: '.implode('; ', array_slice($mismatches, 0, 10))
                .'. Action: do not restore this file; use the previous known-good backup.'
            );
        }

        $actualTotal = array_sum($tableCounts);

        if ($actualTotal !== (int) $manifest['total_rows']) {
            throw new RuntimeException(sprintf(
                'total row count mismatch: manifest=%d actual=%d.',
                (int) $manifest['total_rows'],
                $actualTotal,
            ));
        }
    }
}
