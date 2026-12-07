<?php

namespace Tests\Feature\Vps;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Executable contract for P5-09 `backup:verify`.
 *
 * Every fixture is a real SQLite file in the system temp directory. One test
 * consumes an actual artifact produced by scripts/backup-sqlite.sh; the rest
 * corrupt or bend a valid artifact so each rejection path is exercised without
 * a live VPS. What this test does NOT prove: production backup storage, a live
 * scheduler, encrypted artifacts (rejected with an actionable message), or
 * offsite age behaviour.
 */
class BackupVerifyTest extends TestCase
{
    private string $repo;

    private string $work;

    private string $script;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = str_replace('\\', '/', dirname(__DIR__, 3));
        $this->work = str_replace('\\', '/', sys_get_temp_dir())
            .'/minepos-p509-'.bin2hex(random_bytes(6));
        $this->script = $this->repo.'/scripts/backup-verify.sh';

        mkdir($this->work, 0777, true);

        $this->assertFileExists($this->script);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->work);

        parent::tearDown();
    }

    public function test_real_backup_from_backup_script_passes_all_checks_without_touching_the_active_db(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createHealthyDatabase($sourcePath, wal: true);

        $backupDir = $this->work.'/real-backups';
        $process = new Process(
            ['bash', $this->repo.'/scripts/backup-sqlite.sh'],
            $this->repo,
            [
                'SQLITE_DB_PATH' => $sourcePath,
                'DB_DATABASE' => '',
                'BACKUP_DIR' => $backupDir,
                'SQLITE_CONTAINER' => '',
                'SQLITE_BACKUP_ENGINE' => 'auto',
                'AGE_RECIPIENT' => '',
                'GPG_RECIPIENT' => '',
                'BACKUP_RETENTION_DAYS' => '',
            ],
            null,
            120,
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $artifacts = glob($backupDir.'/sqlite-*.sqlite') ?: [];
        $this->assertCount(1, $artifacts);
        $artifact = $artifacts[0];

        $activePath = $this->work.'/active.sqlite';
        $active = $this->createHealthyDatabase($activePath);
        $activeHash = hash_file('sha256', $activePath);
        $active = null;

        $artifactHash = hash_file('sha256', $artifact);

        [$exit, $stdout, $stderr] = $this->runArtisan(
            ['--path='.$artifact],
            [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $activePath,
            ],
        );

        $this->assertSame(0, $exit, $stdout.$stderr);
        $this->assertStringContainsString('backup:verify OK', $stdout);
        $this->assertStringContainsString('checksum=ok source=sidecar', $stdout);
        $this->assertStringContainsString('integrity=ok foreign_keys=0 tables=3 rows=17', $stdout);
        $this->assertStringContainsString('age_hours=', $stdout);

        // Verification is read-only: neither the artifact nor the active DB
        // may change, and no SQLite sidecar files may be created next to the
        // backup.
        $this->assertSame($artifactHash, hash_file('sha256', $artifact));
        $this->assertSame($activeHash, hash_file('sha256', $activePath));
        $this->assertFileDoesNotExist($artifact.'-wal');
        $this->assertFileDoesNotExist($artifact.'-shm');
        $this->assertFileDoesNotExist($activePath.'-wal');
        $this->assertFileDoesNotExist($activePath.'-shm');

        $source = null;
    }

    public function test_bad_checksum_fails_with_actionable_alert(): void
    {
        $path = $this->work.'/sqlite-bad-checksum.sqlite';
        $this->createHealthyDatabase($path);
        $this->writeMetadata($path);

        // Flip one byte without changing the file size so the size check and
        // manifest still pass; only the SHA-256 comparison can catch this.
        $bytes = (string) file_get_contents($path);
        $offset = strlen($bytes) - 1;
        $bytes[$offset] = chr(ord($bytes[$offset]) ^ 0xFF);
        file_put_contents($path, $bytes);

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ALERT: backup verification failed', $stderr);
        $this->assertStringContainsString('checksum mismatch', $stderr);
        $this->assertStringContainsString('Action:', $stderr);
    }

    public function test_empty_backup_fails(): void
    {
        $path = $this->work.'/sqlite-empty.sqlite';
        file_put_contents($path, '');

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit, 'a zero-byte backup must fail');
        $this->assertStringContainsString('backup is empty (0 bytes)', $stderr);
        $this->assertStringContainsString('ALERT:', $stderr);
    }

    public function test_corrupt_database_fails_integrity_check(): void
    {
        $path = $this->work.'/sqlite-corrupt.sqlite';
        $this->createHealthyDatabase($path);
        $counts = $this->tableCounts($path);

        $bytes = (string) file_get_contents($path);
        $this->assertGreaterThan(1000, strlen($bytes));
        file_put_contents($path, substr($bytes, 0, max(100, strlen($bytes) - 600)));

        // Correct checksum and size for the corrupted file so verification
        // reaches PRAGMA integrity_check instead of failing at the checksum.
        $this->writeMetadata($path, tables: $counts);

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('integrity_check', $stderr);
        $this->assertStringContainsString('ALERT:', $stderr);
    }

    public function test_too_old_backup_fails_and_max_age_override_allows_it(): void
    {
        $path = $this->work.'/sqlite-old.sqlite';
        $this->createHealthyDatabase($path);
        $this->writeMetadata(
            $path,
            createdAt: new DateTimeImmutable('-48 hours', new DateTimeZone('UTC')),
        );

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit, 'a 48-hour-old backup must fail the default 26-hour age check');
        $this->assertStringContainsString('backup is too old', $stderr);
        $this->assertStringContainsString('max-age=26 hours', $stderr);

        [$exit, $stdout, $stderr] = $this->runArtisan([
            '--path='.$path,
            '--max-age=72',
        ]);

        $this->assertSame(0, $exit, $stdout.$stderr);
        $this->assertStringContainsString('backup:verify OK', $stdout);
        $this->assertStringContainsString('max_age_hours=72', $stdout);
    }

    public function test_foreign_key_violation_fails(): void
    {
        $path = $this->work.'/sqlite-bad-fk.sqlite';
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))');
        $pdo->exec('INSERT INTO children (id, parent_id) VALUES (1, 99)');
        $pdo = null;

        $this->writeMetadata($path);

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit, 'integrity_check is ok; only foreign_key_check catches this database');
        $this->assertStringContainsString('foreign_key_check failed', $stderr);
        $this->assertStringContainsString('ALERT:', $stderr);
    }

    public function test_row_count_mismatch_against_the_manifest_fails(): void
    {
        $path = $this->work.'/sqlite-row-mismatch.sqlite';
        $this->createHealthyDatabase($path);
        $this->writeMetadata($path);

        $manifestPath = $path.'.manifest.json';
        $manifest = $this->readManifest($manifestPath);
        $manifest['tables']['orders']--;
        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('row count mismatch: orders', $stderr);
        $this->assertStringContainsString('ALERT:', $stderr);
    }

    public function test_missing_backup_and_missing_manifest_both_fail(): void
    {
        $missing = $this->work.'/does-not-exist.sqlite';

        [$exit, , $stderr] = $this->runArtisan(['--path='.$missing]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('backup not found', $stderr);

        $path = $this->work.'/sqlite-no-manifest.sqlite';
        $this->createHealthyDatabase($path);

        [$exit, , $stderr] = $this->runArtisan(['--path='.$path]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('manifest not found', $stderr);
    }

    public function test_expected_checksum_and_custom_manifest_options_are_honored(): void
    {
        $path = $this->work.'/sqlite-custom-manifest.sqlite';
        $this->createHealthyDatabase($path);

        $manifestPath = $this->work.'/custom-manifest.json';
        $sha = (string) hash_file('sha256', $path);
        $this->writeMetadata($path, manifestPath: $manifestPath, writeSidecar: false);

        [$exit, $stdout, $stderr] = $this->runArtisan([
            $path,
            '--manifest='.$manifestPath,
            '--checksum='.$sha,
        ]);

        $this->assertSame(0, $exit, $stdout.$stderr);
        $this->assertStringContainsString('checksum=ok source=--checksum', $stdout);

        [$exit, , $stderr] = $this->runArtisan([
            $path,
            '--manifest='.$manifestPath,
            '--checksum='.str_repeat('0', 64),
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--checksum and manifest disagree', $stderr);
    }

    public function test_defaults_to_the_newest_backup_in_the_backup_directory(): void
    {
        $dir = $this->work.'/default-dir';
        mkdir($dir, 0777, true);

        $older = $dir.'/sqlite-older.sqlite';
        $newer = $dir.'/sqlite-newer.sqlite';

        $this->createHealthyDatabase($older);
        $this->writeMetadata($older);
        $this->createHealthyDatabase($newer);
        $this->writeMetadata($newer);

        touch($older, time() - 3600);
        touch($newer, time() - 60);

        [$exit, $stdout, $stderr] = $this->runArtisan(['--dir='.$dir]);

        $this->assertSame(0, $exit, $stdout.$stderr);
        $this->assertStringContainsString('backup:verify OK', $stdout);
        $this->assertStringContainsString(basename($newer), $stdout);
        $this->assertStringNotContainsString(basename($older), $stdout);

        $emptyDir = $this->work.'/empty-dir';
        mkdir($emptyDir, 0777, true);

        [$exit, , $stderr] = $this->runArtisan(['--dir='.$emptyDir]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no backup found', $stderr);
    }

    public function test_script_wrapper_passes_a_good_backup_and_fails_a_tampered_one(): void
    {
        $path = $this->work.'/sqlite-script.sqlite';
        $this->createHealthyDatabase($path);
        $this->writeMetadata($path);

        [$exit, $stdout, $stderr] = $this->runScript([$path]);

        $this->assertSame(0, $exit, $stdout.$stderr);
        $this->assertStringContainsString('backup:verify OK', $stdout);

        file_put_contents($path, 'tampered', FILE_APPEND);

        [$exit, , $stderr] = $this->runScript([$path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ALERT:', $stderr);
        $this->assertStringContainsString('backup verification failed', $stderr);
    }

    private function createHealthyDatabase(string $path, bool $wal = false): PDO
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        if ($wal) {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA wal_autocheckpoint = 0');
        }

        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), total NUMERIC NOT NULL)');
        $pdo->exec('CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders(id), qty INTEGER NOT NULL)');

        $pdo->beginTransaction();

        for ($id = 1; $id <= 3; $id++) {
            $pdo->exec("INSERT INTO users (id, name) VALUES ({$id}, 'user-{$id}')");
        }

        for ($id = 1; $id <= 5; $id++) {
            $userId = (($id - 1) % 3) + 1;
            $pdo->exec("INSERT INTO orders (id, user_id, total) VALUES ({$id}, {$userId}, ".($id * 1000).')');
        }

        for ($id = 1; $id <= 9; $id++) {
            $orderId = (($id - 1) % 5) + 1;
            $pdo->exec("INSERT INTO order_items (id, order_id, qty) VALUES ({$id}, {$orderId}, {$id})");
        }

        $pdo->commit();

        return $pdo;
    }

    /**
     * @return array<string, int>
     */
    private function tableCounts(string $path): array
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $counts = [];

        foreach ($pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $quoted = '"'.str_replace('"', '""', (string) $name).'"';
            $counts[(string) $name] = (int) $pdo->query('SELECT COUNT(*) FROM '.$quoted)->fetchColumn();
        }

        $pdo = null;

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, int>|null  $tables
     * @return array<string, mixed>
     */
    private function writeMetadata(
        string $path,
        array $overrides = [],
        ?string $sidecarHash = null,
        ?DateTimeImmutable $createdAt = null,
        ?array $tables = null,
        ?string $manifestPath = null,
        bool $writeSidecar = true,
    ): array {
        $tables ??= $this->tableCounts($path);
        $sha = (string) hash_file('sha256', $path);
        $bytes = (int) filesize($path);

        $manifest = array_replace([
            'manifest_version' => 1,
            'tool' => 'tests/Feature/Vps/BackupVerifyTest.php',
            'created_at' => ($createdAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s\Z'),
            'source' => $path,
            'file' => basename($path),
            'sha256' => $sha,
            'bytes' => $bytes,
            'plaintext_sha256' => $sha,
            'plaintext_bytes' => $bytes,
            'engine' => 'test-fixture',
            'encryption' => 'none',
            'integrity_check' => 'ok',
            'foreign_key_violations' => 0,
            'tables' => (object) $tables,
            'total_rows' => array_sum($tables),
        ], $overrides);

        $target = $manifestPath ?? $path.'.manifest.json';
        file_put_contents(
            $target,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );

        if ($writeSidecar) {
            file_put_contents(
                $path.'.sha256',
                ($sidecarHash ?? $sha).'  '.basename($path)."\n",
            );
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, 'manifest must be valid JSON');

        return $decoded;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{0: int, 1: string, 2: string}
     */
    private function runArtisan(array $arguments, array $environment = []): array
    {
        $process = new Process(
            array_merge([PHP_BINARY, $this->repo.'/artisan', 'backup:verify', '--no-ansi', '--no-interaction'], $arguments),
            $this->repo,
            $environment,
            null,
            120,
        );
        $process->run();

        return [
            $process->getExitCode() ?? -1,
            $process->getOutput(),
            $process->getErrorOutput(),
        ];
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: int, 1: string, 2: string}
     */
    private function runScript(array $arguments): array
    {
        $process = new Process(
            array_merge(['bash', $this->script], $arguments),
            $this->repo,
            null,
            null,
            120,
        );
        $process->run();

        return [
            $process->getExitCode() ?? -1,
            $process->getOutput(),
            $process->getErrorOutput(),
        ];
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
