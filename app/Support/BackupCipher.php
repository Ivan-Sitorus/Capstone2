<?php

namespace App\Support;

use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Enkripsi bundle `offline:export` dengan libsodium secretstream (P7-07).
 *
 * Format file: magic 8 byte + versi 1 byte + header secretstream 24 byte,
 * lalu frame `uint32 little-endian length + ciphertext`. Setiap file memakai
 * header acak sendiri; chunk 1 MiB sehingga export/import tidak perlu memuat
 * seluruh data ke memori. AEAD secretstream mengautentikasi setiap frame,
 * termasuk tag final, sehingga byte yang diubah atau file yang terpotong
 * ditolak sebelum satu baris pun diimpor.
 *
 * Kunci 32 byte selalu berasal dari luar bundle: env `MINEPOS_BACKUP_KEY`
 * atau `--key-file`. Kunci/derived key tidak pernah dicetak; parameter
 * bertanda #[SensitiveParameter] agar tidak muncul di stack trace.
 */
final class BackupCipher
{
    public const ENV_KEY = 'MINEPOS_BACKUP_KEY';

    public const MAGIC = 'MINEPOS1';

    public const FORMAT_VERSION = 1;

    public const CHUNK_BYTES = 1048576;

    public const ENCRYPTED_SUFFIX = '.enc';

    public const ENCRYPTED_MANIFEST_FILE = 'manifest.json.enc';

    /**
     * Pastikan ext-sodium tersedia sebelum menyentuh data bisnis.
     */
    public static function assertSupported(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException(
                'Enkripsi backup membutuhkan ekstensi PHP sodium (ext-sodium), tetapi ekstensi tersebut tidak aktif. '
                .'Aktifkan ext-sodium pada build PHP perangkat/server; jangan menulis backup tanpa enkripsi.'
            );
        }
    }

    public static function isEncryptedDirectory(string $directory): bool
    {
        return is_file(rtrim($directory, '/\\').DIRECTORY_SEPARATOR.self::ENCRYPTED_MANIFEST_FILE);
    }

    /**
     * Resolusi kunci: `--key-file` menang atas env `MINEPOS_BACKUP_KEY`.
     * File kunci ditolak bila berada di direktori export atau storage aplikasi.
     */
    public static function resolveKey(?string $keyFile, ?string $directoryToExclude = null): string
    {
        self::assertSupported();

        if (is_string($keyFile) && trim($keyFile) !== '') {
            return self::keyFromFile(trim($keyFile), $directoryToExclude);
        }

        $environment = self::environmentKey();

        if ($environment !== null) {
            return self::parseKeyMaterial($environment, 'environment '.self::ENV_KEY);
        }

        throw new RuntimeException(sprintf(
            'Backup terenkripsi membutuhkan kunci. Set %s (32 byte dalam hex/base64) '
            .'atau gunakan --key-file=<path>. Kunci tidak boleh disimpan di direktori export atau di storage aplikasi.',
            self::ENV_KEY,
        ));
    }

    /**
     * Enkripsi seluruh isi string (dipakai untuk manifest yang kecil).
     */
    public static function encryptString(string $plaintext, #[SensitiveParameter] string $key): string
    {
        self::assertSupported();

        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $payload = self::MAGIC.chr(self::FORMAT_VERSION).$header;
        $length = strlen($plaintext);

        if ($length === 0) {
            return $payload.self::frame(sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                '',
                '',
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
            ));
        }

        for ($offset = 0; $offset < $length; $offset += self::CHUNK_BYTES) {
            $chunk = substr($plaintext, $offset, self::CHUNK_BYTES);
            $tag = $offset + strlen($chunk) >= $length
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

            $payload .= self::frame(sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag));
        }

        return $payload;
    }

    /**
     * Dekripsi string yang dihasilkan `encryptString`. Kegagalan autentikasi
     * (kunci salah atau ciphertext diubah) selalu menjadi RuntimeException
     * yang tidak memuat kunci.
     */
    public static function decryptString(string $ciphertext, #[SensitiveParameter] string $key): string
    {
        self::assertSupported();

        $headerLength = strlen(self::MAGIC) + 1 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

        if (strlen($ciphertext) < $headerLength + 4) {
            throw new RuntimeException('Ciphertext backup tidak valid: header terpotong.');
        }

        if (substr($ciphertext, 0, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('File bukan bundle backup MinePOS yang terenkripsi.');
        }

        $version = ord($ciphertext[strlen(self::MAGIC)]);

        if ($version !== self::FORMAT_VERSION) {
            throw new RuntimeException(sprintf(
                'Versi format ciphertext tidak didukung: %d (didukung: %d).',
                $version,
                self::FORMAT_VERSION,
            ));
        }

        $header = substr(
            $ciphertext,
            strlen(self::MAGIC) + 1,
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES,
        );
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);

        if ($state === false) {
            throw new RuntimeException('Kunci backup salah atau header ciphertext rusak.');
        }

        $total = strlen($ciphertext);
        $offset = $headerLength;
        $plaintext = '';

        while ($offset < $total) {
            if ($offset + 4 > $total) {
                throw new RuntimeException('Ciphertext backup terpotong: panjang frame tidak lengkap.');
            }

            $frameLength = unpack('V', substr($ciphertext, $offset, 4))[1];
            $offset += 4;

            if ($frameLength < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                || $frameLength > self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new RuntimeException('Ciphertext backup tidak valid: panjang frame di luar batas.');
            }

            if ($offset + $frameLength > $total) {
                throw new RuntimeException('Ciphertext backup terpotong: isi frame tidak lengkap.');
            }

            $frame = substr($ciphertext, $offset, $frameLength);
            $offset += $frameLength;
            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $frame);

            if ($result === false) {
                throw new RuntimeException(
                    'Ciphertext backup rusak atau kunci salah: tag autentikasi gagal (file diubah atau kunci berbeda).'
                );
            }

            [$chunk, $tag] = $result;
            $plaintext .= $chunk;

            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if ($offset !== $total) {
                    throw new RuntimeException('Ciphertext backup memuat data setelah frame final.');
                }

                return $plaintext;
            }
        }

        throw new RuntimeException('Ciphertext backup terpotong: frame final tidak ditemukan.');
    }

    /**
     * Tulis ciphertext secara atomik (dipakai untuk manifest).
     */
    public static function writeEncryptedFile(string $path, string $contents, #[SensitiveParameter] string $key): void
    {
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(4));

        if (file_put_contents($temporary, self::encryptString($contents, $key)) === false) {
            @unlink($temporary);

            throw new RuntimeException("Manifest terenkripsi tidak dapat ditulis: {$temporary}");
        }

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Manifest terenkripsi tidak dapat dipindahkan ke: {$path}");
        }
    }

    public static function readEncryptedFile(string $path, #[SensitiveParameter] string $key): string
    {
        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException("File terenkripsi tidak dapat dibaca: {$path}");
        }

        return self::decryptString($raw, $key);
    }

    /**
     * Dekripsi satu file data secara streaming ke path tujuan. Penulisan
     * memakai file sementara + rename agar file setengah jadi tidak pernah
     * dianggap hasil restore yang valid.
     */
    public static function decryptFile(string $source, string $destination, #[SensitiveParameter] string $key): void
    {
        self::assertSupported();

        $input = @fopen($source, 'rb');

        if ($input === false) {
            throw new RuntimeException("File terenkripsi tidak dapat dibaca: {$source}");
        }

        $temporary = $destination.'.tmp-'.bin2hex(random_bytes(4));
        $output = @fopen($temporary, 'wb');

        if ($output === false) {
            fclose($input);

            throw new RuntimeException("File hasil dekripsi tidak dapat dibuat: {$temporary}");
        }

        try {
            $header = self::readHeader($input, $source);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);

            if ($state === false) {
                throw new RuntimeException('Kunci backup salah atau header ciphertext rusak.');
            }

            while (true) {
                $lengthBytes = self::readExactly($input, 4, $source);

                if ($lengthBytes === null) {
                    throw new RuntimeException('Ciphertext backup terpotong: frame final tidak ditemukan.');
                }

                $frameLength = unpack('V', $lengthBytes)[1];

                if ($frameLength < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                    || $frameLength > self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new RuntimeException('Ciphertext backup tidak valid: panjang frame di luar batas.');
                }

                $frame = self::readExactly($input, $frameLength, $source);

                if ($frame === null) {
                    throw new RuntimeException('Ciphertext backup terpotong: isi frame tidak lengkap.');
                }

                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $frame);

                if ($result === false) {
                    throw new RuntimeException(
                        'Ciphertext backup rusak atau kunci salah: tag autentikasi gagal (file diubah atau kunci berbeda).'
                    );
                }

                [$chunk, $tag] = $result;

                if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Gagal menulis hasil dekripsi: {$temporary}");
                }

                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $extra = fread($input, 1);

                    if ($extra !== '' && $extra !== false) {
                        throw new RuntimeException('Ciphertext backup memuat data setelah frame final.');
                    }

                    break;
                }
            }
        } catch (Throwable $exception) {
            fclose($input);
            fclose($output);
            @unlink($temporary);

            throw $exception;
        }

        fclose($input);

        if (! fclose($output)) {
            @unlink($temporary);

            throw new RuntimeException("File hasil dekripsi tidak dapat ditutup: {$temporary}");
        }

        if (! rename($temporary, $destination)) {
            @unlink($temporary);

            throw new RuntimeException("File hasil dekripsi tidak dapat dipindahkan ke: {$destination}");
        }
    }

    /**
     * @param  resource  $handle
     */
    private static function readHeader($handle, string $source): string
    {
        $prefix = self::readExactly($handle, strlen(self::MAGIC) + 1, $source);

        if ($prefix === null || substr($prefix, 0, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException("File bukan bundle backup MinePOS yang terenkripsi: {$source}");
        }

        $version = ord($prefix[strlen(self::MAGIC)]);

        if ($version !== self::FORMAT_VERSION) {
            throw new RuntimeException(sprintf(
                'Versi format ciphertext tidak didukung di %s: %d (didukung: %d).',
                $source,
                $version,
                self::FORMAT_VERSION,
            ));
        }

        $header = self::readExactly($handle, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES, $source);

        if ($header === null) {
            throw new RuntimeException("Ciphertext backup terpotong: header tidak lengkap ({$source}).");
        }

        return $header;
    }

    /**
     * @param  resource  $handle
     */
    private static function readExactly($handle, int $length, string $source): ?string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = fread($handle, $length - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                return null;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    private static function frame(string $cipher): string
    {
        return pack('V', strlen($cipher)).$cipher;
    }

    private static function keyFromFile(string $path, ?string $directoryToExclude): string
    {
        $real = realpath($path);

        if ($real === false || ! is_file($real)) {
            throw new RuntimeException("File kunci backup tidak ditemukan: {$path}");
        }

        self::assertKeyLocation($real, $directoryToExclude);

        $raw = file_get_contents($real);

        if ($raw === false) {
            throw new RuntimeException("File kunci backup tidak dapat dibaca: {$path}");
        }

        // File biner 32 byte diterima apa adanya; selain itu harus hex/base64.
        if (strlen($raw) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            return $raw;
        }

        return self::parseKeyMaterial($raw, 'file '.$real);
    }

    private static function assertKeyLocation(string $keyPath, ?string $directoryToExclude): void
    {
        if ($directoryToExclude !== null) {
            $directory = realpath($directoryToExclude);

            if ($directory !== false && self::isWithin($keyPath, $directory)) {
                throw new RuntimeException(
                    'Kunci backup tidak boleh berada di direktori export; simpan kunci di luar bundle/perangkat.'
                );
            }
        }

        $storage = realpath(storage_path());

        if ($storage !== false && self::isWithin($keyPath, $storage)) {
            throw new RuntimeException(
                'File kunci backup tidak boleh berada di storage aplikasi (app data dir); simpan kunci di luar perangkat.'
            );
        }
    }

    private static function isWithin(string $path, string $directory): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $directory = rtrim(str_replace('\\', '/', $directory), '/');

        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $directory = strtolower($directory);
        }

        return $path === $directory || str_starts_with($path, $directory.'/');
    }

    private static function parseKeyMaterial(string $material, string $source): string
    {
        $material = trim($material);

        if ($material === '') {
            throw new RuntimeException("Kunci backup dari {$source} kosong. Nilai kunci tidak dicetak.");
        }

        $key = null;

        if (preg_match('/^[0-9a-fA-F]{64}$/', $material) === 1) {
            $decoded = hex2bin($material);
            $key = $decoded === false ? null : $decoded;
        } else {
            $decoded = base64_decode($material, true);
            $key = $decoded === false ? null : $decoded;
        }

        if ($key === null || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException(sprintf(
                'Kunci backup dari %s tidak valid: harus tepat 32 byte dalam format hex 64 karakter atau base64. '
                .'Nilai kunci tidak dicetak.',
                $source,
            ));
        }

        return $key;
    }

    private static function environmentKey(): ?string
    {
        foreach ([getenv(self::ENV_KEY), $_SERVER[self::ENV_KEY] ?? null, $_ENV[self::ENV_KEY] ?? null] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
