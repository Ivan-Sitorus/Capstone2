<?php

namespace Tests\Feature\Offline;

use App\Support\BackupCipher;
use App\Support\BackupCipherWriter;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * P7-07: format secretstream per file harus menangani payload beberapa chunk
 * (1 MiB) tanpa memuat seluruh isi ke memori dan menolak ciphertext yang diubah.
 */
class BackupCipherStreamTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-cipher-'.bin2hex(random_bytes(6));

        if (! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            $this->fail('Direktori test cipher tidak dapat dibuat.');
        }

        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            // issue: P7-07; expires: 2027-06-30
            $this->markTestSkipped('P7-07 membutuhkan ext-sodium; aktifkan extension=sodium.');
        }
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_multichunk_file_round_trip_preserves_plaintext_and_checksum(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
        $plaintext = str_repeat("MinePOS-jsonl-line-0123456789\n", 4096).str_repeat('x', 2_500_000);

        $this->assertGreaterThan(BackupCipher::CHUNK_BYTES * 2, strlen($plaintext));

        $encryptedPath = $this->directory.DIRECTORY_SEPARATOR.'data.jsonl.enc';
        $writer = new BackupCipherWriter($encryptedPath, $key);

        foreach (str_split($plaintext, 8192) as $piece) {
            $writer->write($piece);
        }

        $sealed = $writer->close();

        $this->assertSame(strlen($plaintext), $sealed['bytes']);
        $this->assertSame(hash('sha256', $plaintext), $sealed['sha256']);
        $this->assertSame(filesize($encryptedPath), $sealed['cipher_bytes']);
        $this->assertSame(strtolower((string) hash_file('sha256', $encryptedPath)), $sealed['cipher_sha256']);
        $this->assertGreaterThan(strlen($plaintext), $sealed['cipher_bytes']);

        $decryptedPath = $this->directory.DIRECTORY_SEPARATOR.'data.jsonl';
        BackupCipher::decryptFile($encryptedPath, $decryptedPath, $key);

        $this->assertSame($plaintext, file_get_contents($decryptedPath));
        $this->assertSame(hash('sha256', $plaintext), hash_file('sha256', $decryptedPath));
    }

    public function test_multichunk_file_with_flipped_byte_is_rejected(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
        $plaintext = str_repeat('abcdefghij', BackupCipher::CHUNK_BYTES);

        $encryptedPath = $this->directory.DIRECTORY_SEPARATOR.'tampered.jsonl.enc';
        $writer = new BackupCipherWriter($encryptedPath, $key);

        foreach (str_split($plaintext, 65536) as $piece) {
            $writer->write($piece);
        }

        $writer->close();

        $raw = (string) file_get_contents($encryptedPath);
        $offset = strlen(BackupCipher::MAGIC)
            + 1
            + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
            + 4
            + BackupCipher::CHUNK_BYTES
            + 8;
        $this->assertGreaterThan($offset, strlen($raw));

        $raw[$offset] = $raw[$offset] === 'X' ? 'Y' : 'X';
        file_put_contents($encryptedPath, $raw);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tag autentikasi');

        BackupCipher::decryptFile($encryptedPath, $this->directory.DIRECTORY_SEPARATOR.'tampered.jsonl', $key);
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
