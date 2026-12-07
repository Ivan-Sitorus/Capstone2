<?php

namespace Tests\Feature\Vps;

use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Executable contract for the SQLite backup/restore drill (P5-06).
 *
 * Docker and a live VPS are not available in CI. Every test below creates a
 * real WAL-mode SQLite database in the system temp directory and invokes the
 * actual bash scripts, so the SQLite backup API, checksum, manifest, row
 * counts, integrity_check, and foreign_key_check are exercised for real.
 *
 * What this test does NOT prove: a live VPS deployment, a Docker named-volume
 * restore, encryption with a real age/gpg key, or the RTO/RPO of production
 * hardware. Those remain operator steps documented in the scripts.
 */
class SqliteBackupRestoreTest extends TestCase
{
    private string $repo;

    private string $work;

    private string $backupScript;

    private string $restoreScript;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = str_replace('\\', '/', dirname(__DIR__, 3));
        $this->work = str_replace('\\', '/', sys_get_temp_dir())
            .'/minepos-p506-'.bin2hex(random_bytes(6));

        $this->backupScript = $this->repo.'/scripts/backup-sqlite.sh';
        $this->restoreScript = $this->repo.'/scripts/restore-sqlite.sh';

        mkdir($this->work, 0777, true);

        $this->assertFileExists($this->backupScript);
        $this->assertFileExists($this->restoreScript);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->work);

        parent::tearDown();
    }

    public function test_scripts_document_wal_safe_backup_and_stop_writers_restore_contract(): void
    {
        $backup = (string) file_get_contents($this->backupScript);
        $restore = (string) file_get_contents($this->restoreScript);

        // Backup must use the SQLite backup API and must never cp a live DB.
        $this->assertStringContainsString('.backup', $backup);
        $this->assertStringContainsString('VACUUM INTO', $backup);
        $this->assertStringContainsString('foreign_key_check', $backup);
        $this->assertStringContainsString('integrity_check', $backup);
        $this->assertStringContainsString('sha256sum', $backup);
        $this->assertStringContainsString('DB_DATABASE', $backup);
        $this->assertStringContainsString('AGE_RECIPIENT', $backup);
        $this->assertStringContainsString('GPG_RECIPIENT', $backup);
        $this->assertStringContainsString('BACKUP_RETENTION_DAYS', $backup);
        $this->assertDoesNotMatchRegularExpression(
            '/^\s*cp\s+/m',
            $backup,
            'The backup script must not raw-copy a live SQLite database.',
        );

        // Restore must document that stopping writers is the operator's job.
        $this->assertStringContainsString('STOP WRITERS FIRST', $restore);
        $this->assertStringContainsString('docker compose stop app worker', $restore);
        $this->assertStringContainsString('--force', $restore);
        $this->assertStringContainsString('foreign_key_check', $restore);
        $this->assertStringContainsString('integrity_check', $restore);
        $this->assertStringContainsString('row count mismatch', $restore);
        $this->assertStringContainsString('pre-restore', $restore);
    }

    public function test_backup_creates_a_valid_snapshot_with_wal_rows_checksum_and_manifest(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createSourceDatabase($sourcePath);

        // The test's own connection keeps committed frames in -wal; if the
        // script copied only the main file, the snapshot would lose rows.
        $this->assertFileExists($sourcePath.'-wal');
        $this->assertGreaterThan(0, (int) filesize($sourcePath.'-wal'));

        [$exit, , $stderr, $backupDir] = $this->runBackup($sourcePath);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('integrity=ok', $stderr);
        $this->assertStringContainsString('foreign_keys=0', $stderr);

        $artifacts = $this->artifacts($backupDir);
        $this->assertCount(1, $artifacts, 'exactly one snapshot was expected');
        $artifact = $artifacts[0];

        $this->assertSame('SQLite format 3', rtrim((string) file_get_contents($artifact, false, null, 0, 15), "\0"));
        $this->assertGreaterThan(0, (int) filesize($artifact));

        $sidecar = $artifact.'.sha256';
        $manifestPath = $artifact.'.manifest.json';
        $this->assertFileExists($sidecar);
        $this->assertFileExists($manifestPath);

        $sidecarLine = trim((string) file_get_contents($sidecar));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}  '.preg_quote(basename($artifact), '/').'$/', $sidecarLine);
        $this->assertSame(hash_file('sha256', $artifact), substr($sidecarLine, 0, 64));

        $manifest = $this->readManifest($manifestPath);
        $this->assertSame(1, $manifest['manifest_version']);
        $this->assertSame(basename($artifact), $manifest['file']);
        $this->assertSame(hash_file('sha256', $artifact), $manifest['sha256']);
        $this->assertSame(filesize($artifact), $manifest['bytes']);
        $this->assertSame('ok', $manifest['integrity_check']);
        $this->assertSame(0, $manifest['foreign_key_violations']);
        $this->assertSame(3, $manifest['tables']['users']);
        $this->assertSame(5, $manifest['tables']['orders']);
        $this->assertSame(9, $manifest['tables']['order_items']);
        $this->assertSame(17, $manifest['total_rows']);

        $this->assertDatabaseHealthy($artifact, $this->expectedCounts());

        // No partial files may survive a successful run.
        $this->assertSame([], glob($backupDir.'/.sqlite-*') ?: []);

        // Keep the live connection open until after backup; this is what makes
        // the WAL assertion meaningful.
        $source = null;
    }

    public function test_backup_uses_db_database_when_sqlite_db_path_is_empty(): void
    {
        $sourcePath = $this->work.'/fallback.sqlite';
        $source = $this->createSourceDatabase($sourcePath);

        [$exit, , $stderr, $backupDir] = $this->runBackup($sourcePath, [
            'SQLITE_DB_PATH' => '',
            'DB_DATABASE' => $sourcePath,
        ]);

        $this->assertSame(0, $exit, $stderr);
        $this->assertCount(1, $this->artifacts($backupDir));
        $this->assertDatabaseHealthy($this->artifacts($backupDir)[0], $this->expectedCounts());

        $source = null;
    }

    public function test_backup_fails_non_zero_when_the_database_file_is_missing(): void
    {
        $missing = $this->work.'/does-not-exist.sqlite';

        [$exit, , $stderr, $backupDir] = $this->runBackup($missing);

        $this->assertNotSame(0, $exit, 'a missing database must fail the backup');
        $this->assertStringContainsString('database file not found', $stderr);
        $this->assertSame([], $this->artifacts($backupDir), 'no artifact may be published on failure');
    }

    public function test_restore_to_new_target_matches_row_counts_integrity_and_foreign_keys(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createSourceDatabase($sourcePath);
        [$backupExit, , $backupErr, $backupDir] = $this->runBackup($sourcePath);
        $this->assertSame(0, $backupExit, $backupErr);
        $artifact = $this->artifacts($backupDir)[0];

        $target = $this->work.'/restored.sqlite';
        [$exit, , $stderr] = $this->runRestore($artifact, $target, $backupDir);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('checksum=ok', $stderr);
        $this->assertStringContainsString('manifest=yes', $stderr);
        $this->assertStringContainsString('row counts match manifest', $stderr);
        $this->assertFileExists($target);
        $this->assertSame(hash_file('sha256', $artifact), hash_file('sha256', $target));
        $this->assertFileDoesNotExist($target.'-wal');
        $this->assertFileDoesNotExist($target.'-shm');
        $this->assertDatabaseHealthy($target, $this->expectedCounts());
        $this->assertSame([], glob($backupDir.'/.restore-*') ?: []);

        $source = null;
    }

    public function test_restore_refuses_existing_target_without_force_and_snapshots_before_force(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createSourceDatabase($sourcePath);
        [$backupExit, , $backupErr, $backupDir] = $this->runBackup($sourcePath);
        $this->assertSame(0, $backupExit, $backupErr);
        $artifact = $this->artifacts($backupDir)[0];

        $target = $this->work.'/existing.sqlite';
        $existing = new PDO('sqlite:'.$target);
        $existing->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $existing->exec("INSERT INTO marker (value) VALUES ('keep-me')");
        $existing = null;

        [$exit, , $stderr] = $this->runRestore($artifact, $target, $backupDir);
        $this->assertNotSame(0, $exit, 'restore over an existing database without --force must fail');
        $this->assertStringContainsString('target exists', $stderr);
        $this->assertSame(['keep-me'], $this->column($target, 'SELECT value FROM marker'));

        [$exit, , $stderr] = $this->runRestore($artifact, $target, $backupDir, ['--force']);
        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('safety copy:', $stderr);
        $this->assertDatabaseHealthy($target, $this->expectedCounts());

        $safetyFiles = glob($backupDir.'/pre-restore-sqlite-*.sqlite') ?: [];
        $this->assertCount(1, $safetyFiles, 'a pre-restore snapshot must exist');
        $this->assertFileExists($safetyFiles[0].'.sha256');
        $this->assertSame(hash_file('sha256', $safetyFiles[0]), $this->sidecarHash($safetyFiles[0]));
        $this->assertSame(['keep-me'], $this->column($safetyFiles[0], 'SELECT value FROM marker'));

        $source = null;
    }

    public function test_restore_rejects_a_tampered_checksum_before_touching_the_target(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createSourceDatabase($sourcePath);
        [$backupExit, , $backupErr, $backupDir] = $this->runBackup($sourcePath);
        $this->assertSame(0, $backupExit, $backupErr);
        $artifact = $this->artifacts($backupDir)[0];

        file_put_contents($artifact, 'tampered', FILE_APPEND);

        $target = $this->work.'/must-not-exist.sqlite';
        [$exit, , $stderr] = $this->runRestore($artifact, $target, $backupDir);

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('checksum', $stderr);
        $this->assertFileDoesNotExist($target);

        $source = null;
    }

    public function test_restore_rejects_row_count_mismatch_against_the_manifest(): void
    {
        $sourcePath = $this->work.'/source.sqlite';
        $source = $this->createSourceDatabase($sourcePath);
        [$backupExit, , $backupErr, $backupDir] = $this->runBackup($sourcePath);
        $this->assertSame(0, $backupExit, $backupErr);
        $artifact = $this->artifacts($backupDir)[0];

        $manifestPath = $artifact.'.manifest.json';
        $manifest = $this->readManifest($manifestPath);
        $manifest['tables']['orders']--;
        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
        );

        $target = $this->work.'/must-not-exist.sqlite';
        [$exit, , $stderr] = $this->runRestore($artifact, $target, $backupDir);

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('row count mismatch for orders', $stderr);
        $this->assertFileDoesNotExist($target, 'verification must fail before the target is created');

        $source = null;
    }

    public function test_restore_rejects_foreign_key_violations(): void
    {
        $badDatabase = $this->work.'/bad-fk.sqlite';
        $pdo = new PDO('sqlite:'.$badDatabase);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))');
        $pdo->exec('INSERT INTO children (id, parent_id) VALUES (1, 99)');
        $pdo = null;

        // integrity_check is ok; only foreign_key_check catches this database.
        $this->writeFixtureManifest($badDatabase, [
            'children' => 1,
            'parents' => 0,
        ], 1);

        $target = $this->work.'/must-not-exist.sqlite';
        [$exit, , $stderr] = $this->runRestore($badDatabase, $target, $this->work.'/backups');

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('foreign_key_check', $stderr);
        $this->assertFileDoesNotExist($target);
    }

    /**
     * @return array<string, int>
     */
    private function expectedCounts(): array
    {
        return [
            'order_items' => 9,
            'orders' => 5,
            'users' => 3,
        ];
    }

    private function createSourceDatabase(string $path): PDO
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA wal_autocheckpoint = 0');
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
     * @param  array<string, string>  $overrides
     * @return array{0: int, 1: string, 2: string, 3: string}
     */
    private function runBackup(string $sourcePath, array $overrides = []): array
    {
        $backupDir = $this->work.'/backups-'.bin2hex(random_bytes(4));

        $environment = array_merge([
            'SQLITE_DB_PATH' => $sourcePath,
            'DB_DATABASE' => '',
            'BACKUP_DIR' => $backupDir,
            'SQLITE_CONTAINER' => '',
            'SQLITE_BACKUP_ENGINE' => 'auto',
            'AGE_RECIPIENT' => '',
            'GPG_RECIPIENT' => '',
            'BACKUP_RETENTION_DAYS' => '',
        ], $overrides);

        [$exit, $stdout, $stderr] = $this->runBash($this->backupScript, [], $environment);

        return [$exit, $stdout, $stderr, $backupDir];
    }

    /**
     * @param  list<string>  $scriptArgs
     * @return array{0: int, 1: string, 2: string}
     */
    private function runRestore(string $artifact, string $target, string $backupDir, array $scriptArgs = []): array
    {
        return $this->runBash(
            $this->restoreScript,
            array_merge([$artifact, $target], $scriptArgs),
            [
                'BACKUP_DIR' => $backupDir,
                'SQLITE_DB_PATH' => '',
                'DB_DATABASE' => '',
                'SQLITE_VOLUME' => '',
                'RESTORE_DECRYPT' => 'auto',
                'RESTORE_SKIP_LOCK_CHECK' => '0',
                'AGE_IDENTITY_FILE' => '',
                'GPG_HOMEDIR' => '',
            ],
        );
    }

    /**
     * Invoke a bash script with an explicit environment. Symfony Process
     * passes the argument array and environment safely on Windows (including
     * Cygwin bash) and POSIX hosts.
     *
     * @param  list<string>  $scriptArgs
     * @param  array<string, string>  $environment
     * @return array{0: int, 1: string, 2: string}
     */
    private function runBash(string $script, array $scriptArgs, array $environment): array
    {
        $process = new Process(
            array_merge(['bash', $script], $scriptArgs),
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
     * @return list<string>
     */
    private function artifacts(string $backupDir): array
    {
        return array_values(glob($backupDir.'/sqlite-*.sqlite') ?: []);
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
     * @param  array<string, int>  $expected
     */
    private function assertDatabaseHealthy(string $path, array $expected): void
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM));

        foreach ($expected as $table => $count) {
            $this->assertSame(
                $count,
                (int) $pdo->query('SELECT COUNT(*) FROM "'.$table.'"')->fetchColumn(),
                "row count mismatch for {$table}",
            );
        }

        $pdo = null;
    }

    /**
     * @return list<string>
     */
    private function column(string $path, string $sql): array
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $values = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        $pdo = null;

        return array_map('strval', $values);
    }

    private function sidecarHash(string $artifact): string
    {
        $line = trim((string) file_get_contents($artifact.'.sha256'));

        return substr($line, 0, 64);
    }

    /**
     * Build a valid checksum + manifest for a hand-crafted fixture database so
     * the restore path can be tested independently of a successful backup.
     *
     * @param  array<string, int>  $tables
     */
    private function writeFixtureManifest(string $database, array $tables, int $totalRows): void
    {
        $sha = (string) hash_file('sha256', $database);
        $manifest = [
            'manifest_version' => 1,
            'tool' => 'tests/Feature/Vps/SqliteBackupRestoreTest.php',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => $database,
            'file' => basename($database),
            'sha256' => $sha,
            'bytes' => filesize($database),
            'plaintext_sha256' => $sha,
            'plaintext_bytes' => filesize($database),
            'engine' => 'test-fixture',
            'encryption' => 'none',
            'integrity_check' => 'ok',
            'foreign_key_violations' => 0,
            'tables' => (object) $tables,
            'total_rows' => $totalRows,
        ];

        file_put_contents(
            $database.'.manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );
        file_put_contents($database.'.sha256', $sha.'  '.basename($database)."\n");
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
