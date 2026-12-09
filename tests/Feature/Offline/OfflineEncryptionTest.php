<?php

namespace Tests\Feature\Offline;

use App\Support\BackupCipher;
use App\Support\Manifest;
use FilesystemIterator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * P7-07: bundle `offline:export` terenkripsi libsodium secretstream secara
 * default, kunci di luar bundle, dan import auto-detect bundle terenkripsi.
 * Test berjalan terhadap SQLite sementara, bukan perangkat Android.
 */
class OfflineEncryptionTest extends OfflineTestCase
{
    private string $backupKey;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            // issue: P7-07; expires: 2027-06-30
            $this->markTestSkipped('P7-07 membutuhkan ext-sodium; aktifkan extension=sodium.');
        }

        $this->backupKey = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
        $this->keyFile = $this->temporaryPath('backup.key');
        file_put_contents($this->keyFile, base64_encode($this->backupKey)."\n");
    }

    public function test_export_encrypts_by_default_and_writes_no_plaintext(): void
    {
        $directory = $this->temporaryPath('encrypted-default');
        $this->exportEncrypted($directory);

        $this->assertFileDoesNotExist($this->plainManifestPath($directory));
        $this->assertFileExists($this->encryptedManifestPath($directory));
        $this->assertSame([], glob($directory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'*.jsonl') ?: []);

        foreach (Manifest::TABLES as $table) {
            $this->assertFileDoesNotExist(
                $directory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.$table.'.jsonl'
            );
            $this->assertFileExists($this->encryptedDataPath($directory, $table));
        }

        $encryptedFiles = glob(
            $directory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR.'*.jsonl.enc'
        );
        $this->assertIsArray($encryptedFiles);
        $this->assertCount(count(Manifest::TABLES), $encryptedFiles);

        $manifestCipher = file_get_contents($this->encryptedManifestPath($directory));
        $this->assertNotFalse($manifestCipher);
        $this->assertNull(json_decode($manifestCipher, true));
        $this->assertSame(JSON_ERROR_SYNTAX, json_last_error());
        $this->assertStringNotContainsString('manifest_version', $manifestCipher);

        $orderCode = DB::table('orders')->orderBy('id')->value('order_code');
        $this->assertIsString($orderCode);

        $ordersCipher = file_get_contents($this->encryptedDataPath($directory, 'orders'));
        $this->assertNotFalse($ordersCipher);
        $this->assertNull(json_decode($ordersCipher, true));
        $this->assertStringNotContainsString($orderCode, $ordersCipher);
        $this->assertStringNotContainsString('public_id', $ordersCipher);
        $this->assertStringNotContainsString('order_code', $ordersCipher);
    }

    public function test_explicit_encrypt_flag_is_accepted(): void
    {
        $directory = $this->temporaryPath('encrypted-explicit');

        $this->artisan('offline:export', [
            '--output' => $directory,
            '--key-file' => $this->keyFile,
            '--encrypt' => true,
        ])->assertExitCode(0);

        $this->assertFileExists($this->encryptedManifestPath($directory));
        $this->assertFileDoesNotExist($this->plainManifestPath($directory));
    }

    public function test_export_without_key_fails_and_explains_the_key_requirement(): void
    {
        $directory = $this->temporaryPath('encrypted-no-key');
        $this->clearBackupKeyEnvironment();

        $this->artisan('offline:export', ['--output' => $directory])
            ->expectsOutputToContain('MINEPOS_BACKUP_KEY')
            ->expectsOutputToContain('--key-file')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->plainManifestPath($directory));
        $this->assertFileDoesNotExist($this->encryptedManifestPath($directory));
    }

    public function test_environment_variable_key_is_supported_and_never_printed(): void
    {
        $directory = $this->temporaryPath('encrypted-env');
        $encoded = base64_encode($this->backupKey);
        putenv(BackupCipher::ENV_KEY.'='.$encoded);

        try {
            $buffer = new BufferedOutput;
            $exitCode = Artisan::call('offline:export', ['--output' => $directory], $buffer);
            $output = $buffer->fetch();
        } finally {
            $this->clearBackupKeyEnvironment();
        }

        $this->assertSame(0, $exitCode, $output);
        $this->assertFileExists($this->encryptedManifestPath($directory));
        $this->assertStringNotContainsString($encoded, $output);
        $this->assertStringNotContainsString(bin2hex($this->backupKey), $output);
    }

    public function test_key_file_inside_app_storage_is_rejected(): void
    {
        $directory = $this->temporaryPath('encrypted-storage-key');
        $storageKey = storage_path('app/p7-07-key-'.bin2hex(random_bytes(4)).'.key');

        if (! is_dir(dirname($storageKey))) {
            mkdir(dirname($storageKey), 0775, true);
        }

        file_put_contents($storageKey, base64_encode($this->backupKey)."\n");

        try {
            $this->artisan('offline:export', [
                '--output' => $directory,
                '--key-file' => $storageKey,
            ])
                ->expectsOutputToContain('storage aplikasi')
                ->assertExitCode(1);
        } finally {
            @unlink($storageKey);
        }

        $this->assertFileDoesNotExist($this->encryptedManifestPath($directory));
    }

    public function test_wrong_key_fails_cleanly_without_partial_import(): void
    {
        $directory = $this->temporaryPath('encrypted-wrong-key');
        $this->exportEncrypted($directory);

        $wrongKeyFile = $this->temporaryPath('wrong.key');
        file_put_contents($wrongKeyFile, base64_encode(random_bytes(32))."\n");

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $directory,
            '--key-file' => $wrongKeyFile,
        ])
            ->expectsOutputToContain('tag autentikasi')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_tampered_ciphertext_fails_integrity_check_without_partial_import(): void
    {
        $directory = $this->temporaryPath('encrypted-tampered');
        $this->exportEncrypted($directory);

        $path = $this->encryptedDataPath($directory, 'orders');
        $raw = file_get_contents($path);
        $this->assertNotFalse($raw);

        $offset = strlen(BackupCipher::MAGIC)
            + 1
            + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
            + 4
            + 8;
        $this->assertGreaterThan($offset, strlen($raw));

        $raw[$offset] = $raw[$offset] === 'X' ? 'Y' : 'X';
        file_put_contents($path, $raw);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $directory,
            '--key-file' => $this->keyFile,
        ])
            ->expectsOutputToContain('tag autentikasi')
            ->assertExitCode(1);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_encrypted_round_trip_preserves_row_counts_and_checksums(): void
    {
        $directory = $this->temporaryPath('encrypted-round-trip');
        $this->exportEncrypted($directory);

        $source = $this->decryptManifest($directory);

        $this->assertGreaterThan(0, $source['counts']['orders']);
        $this->assertGreaterThan(0, $source['counts']['order_items']);
        $this->assertGreaterThan(0, $source['counts']['order_payments']);
        $this->assertGreaterThan(0, $source['counts']['menus']);
        $this->assertGreaterThan(0, $source['counts']['ingredients']);
        $this->assertGreaterThan(0, $source['counts']['stock_movements']);
        $this->assertGreaterThan(0, $source['counts']['datamining_runs']);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $directory,
            '--key-file' => $this->keyFile,
        ])->assertExitCode(0);

        $this->assertDatabaseMatchesManifest($source);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $secondDirectory = $this->temporaryPath('encrypted-round-trip-target');
        $this->exportEncrypted($secondDirectory);
        $target = $this->decryptManifest($secondDirectory);

        $this->assertSame($source['counts'], $target['counts']);
        $this->assertSame($source['total_rows'], $target['total_rows']);

        foreach ($source['tables'] as $index => $entry) {
            $this->assertSame($entry['name'], $target['tables'][$index]['name']);
            $this->assertSame($entry['rows'], $target['tables'][$index]['rows'], $entry['name']);
            $this->assertSame($entry['sha256'], $target['tables'][$index]['sha256'], $entry['name']);
            $this->assertSame($entry['bytes'], $target['tables'][$index]['bytes'], $entry['name']);
        }
    }

    public function test_encrypted_dry_run_validates_without_writing(): void
    {
        $directory = $this->temporaryPath('encrypted-dry-run');
        $this->exportEncrypted($directory);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', [
            'directory' => $directory,
            '--dry-run' => true,
            '--key-file' => $this->keyFile,
        ])
            ->expectsOutputToContain('Dry run OK')
            ->assertExitCode(0);

        $this->assertSame(array_fill_keys(Manifest::TABLES, 0), $this->tableCounts());
    }

    public function test_no_encrypt_still_works_and_warns_on_export_and_import(): void
    {
        $directory = $this->temporaryPath('plaintext-debug');

        $this->artisan('offline:export', [
            '--output' => $directory,
            '--no-encrypt' => true,
        ])
            ->expectsOutputToContain('TANPA enkripsi')
            ->assertExitCode(0);

        $this->assertFileExists($this->plainManifestPath($directory));
        $this->assertFileDoesNotExist($this->encryptedManifestPath($directory));

        $manifest = $this->readManifest($directory);

        $this->migrateTargetDatabase();

        $this->artisan('offline:import', ['directory' => $directory])
            ->expectsOutputToContain('TIDAK terenkripsi')
            ->assertExitCode(0);

        $this->assertDatabaseMatchesManifest($manifest);
    }

    public function test_encrypted_bundle_has_no_image_or_chart_references(): void
    {
        $directory = $this->temporaryPath('encrypted-no-images');
        $this->exportEncrypted($directory);

        $manifestJson = BackupCipher::readEncryptedFile(
            $this->encryptedManifestPath($directory),
            $this->backupKey,
        );

        $this->assertSame(0, preg_match('/\.(png|svg)\b|chart/i', $manifestJson));

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            $this->assertSame(
                0,
                preg_match('/\.(png|svg)$/i', $file->getFilename()),
                'Bundle tidak boleh memuat gambar/chart: '.$file->getFilename(),
            );
        }
    }

    private function exportEncrypted(string $directory): void
    {
        $this->artisan('offline:export', [
            '--output' => $directory,
            '--key-file' => $this->keyFile,
        ])->assertExitCode(0);
    }

    /**
     * @return array<string, mixed>
     */
    private function decryptManifest(string $directory): array
    {
        $plain = BackupCipher::readEncryptedFile($this->encryptedManifestPath($directory), $this->backupKey);
        $decoded = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function encryptedManifestPath(string $directory): string
    {
        return $directory.DIRECTORY_SEPARATOR.BackupCipher::ENCRYPTED_MANIFEST_FILE;
    }

    private function plainManifestPath(string $directory): string
    {
        return $directory.DIRECTORY_SEPARATOR.Manifest::MANIFEST_FILE;
    }

    private function encryptedDataPath(string $directory, string $table): string
    {
        return $directory.DIRECTORY_SEPARATOR.Manifest::DATA_DIRECTORY.DIRECTORY_SEPARATOR
            .$table.'.jsonl'.BackupCipher::ENCRYPTED_SUFFIX;
    }

    private function clearBackupKeyEnvironment(): void
    {
        putenv(BackupCipher::ENV_KEY);
        unset($_SERVER[BackupCipher::ENV_KEY], $_ENV[BackupCipher::ENV_KEY]);
    }
}
