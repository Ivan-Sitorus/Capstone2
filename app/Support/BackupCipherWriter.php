<?php

namespace App\Support;

use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Writer streaming untuk satu file JSONL terenkripsi (P7-07).
 *
 * Plaintext di-buffer maksimal satu chunk (1 MiB), lalu di-push sebagai frame
 * secretstream. Dengan begitu export besar tidak perlu muat seluruhnya di
 * memori dan plaintext tidak pernah ditulis utuh ke disk. Hash SHA-256 yang
 * dikembalikan adalah hash plaintext agar kontrak checksum manifest P2-08
 * tetap sama setelah bundle didekripsi.
 */
final class BackupCipherWriter
{
    /** @var resource|null */
    private $handle;

    private string $temporaryPath;

    private string $buffer = '';

    private string $state = '';

    /** @var \HashContext|null */
    private $hash;

    private int $bytes = 0;

    private bool $closed = false;

    public function __construct(
        private readonly string $destinationPath,
        #[SensitiveParameter] string $key,
    ) {
        BackupCipher::assertSupported();

        $this->temporaryPath = $destinationPath.'.tmp-'.bin2hex(random_bytes(4));
        $handle = @fopen($this->temporaryPath, 'wb');

        if ($handle === false) {
            throw new RuntimeException("File data terenkripsi tidak dapat dibuat: {$this->temporaryPath}");
        }

        $this->handle = $handle;

        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

        if (fwrite($this->handle, BackupCipher::MAGIC.chr(BackupCipher::FORMAT_VERSION).$header)
            !== strlen(BackupCipher::MAGIC) + 1 + strlen($header)) {
            $this->abort();

            throw new RuntimeException('Header file terenkripsi gagal ditulis.');
        }

        $this->hash = hash_init('sha256');
    }

    public function __destruct()
    {
        if (! $this->closed) {
            $this->abort();
        }
    }

    public function write(string $plaintext): void
    {
        if ($this->closed) {
            throw new RuntimeException('Writer enkripsi sudah ditutup.');
        }

        if ($plaintext === '') {
            return;
        }

        hash_update($this->hash, $plaintext);
        $this->bytes += strlen($plaintext);
        $this->buffer .= $plaintext;

        while (strlen($this->buffer) >= BackupCipher::CHUNK_BYTES) {
            $chunk = substr($this->buffer, 0, BackupCipher::CHUNK_BYTES);
            $this->buffer = substr($this->buffer, BackupCipher::CHUNK_BYTES);
            $this->push($chunk, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
        }
    }

    /**
     * Tutup frame final, pindahkan file sementara ke tujuan, dan kembalikan
     * checksum plaintext + ciphertext.
     *
     * @return array{bytes: int, sha256: string, cipher_bytes: int, cipher_sha256: string}
     */
    public function close(): array
    {
        if ($this->closed) {
            throw new RuntimeException('Writer enkripsi sudah ditutup.');
        }

        try {
            $this->push($this->buffer, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->buffer = '';

            if (! is_resource($this->handle) || ! fflush($this->handle)) {
                throw new RuntimeException('File data terenkripsi gagal di-flush.');
            }

            if (! fclose($this->handle)) {
                throw new RuntimeException('File data terenkripsi gagal ditutup.');
            }

            $this->handle = null;
            $sha256 = strtolower(hash_final($this->hash));
            $cipherBytes = filesize($this->temporaryPath);
            $cipherSha256 = hash_file('sha256', $this->temporaryPath);

            if ($cipherBytes === false || $cipherSha256 === false) {
                throw new RuntimeException('Checksum file terenkripsi gagal dihitung.');
            }

            if (! rename($this->temporaryPath, $this->destinationPath)) {
                throw new RuntimeException("File terenkripsi tidak dapat dipindahkan ke: {$this->destinationPath}");
            }

            $this->closed = true;

            return [
                'bytes' => $this->bytes,
                'sha256' => $sha256,
                'cipher_bytes' => $cipherBytes,
                'cipher_sha256' => strtolower($cipherSha256),
            ];
        } catch (Throwable $exception) {
            $this->abort();

            throw $exception;
        }
    }

    public function abort(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }

        $this->handle = null;
        @unlink($this->temporaryPath);
    }

    private function push(string $plaintext, int $tag): void
    {
        $state = $this->state;
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plaintext, '', $tag);
        $this->state = $state;
        $frame = pack('V', strlen($cipher)).$cipher;

        if (! is_resource($this->handle) || fwrite($this->handle, $frame) !== strlen($frame)) {
            throw new RuntimeException("Gagal menulis frame terenkripsi: {$this->destinationPath}");
        }
    }
}
