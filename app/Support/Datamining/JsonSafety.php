<?php

namespace App\Support\Datamining;

use InvalidArgumentException;
use JsonException;

/**
 * Penjaga nilai JSON-safe untuk payload data mining v2.
 *
 * Menolak object, closure/RawJs, key terlarang, path/gambar, base64, dan
 * kedalaman berlebih. Tidak ada fallback: nilai yang tidak JSON-safe membuat
 * payload ditolak.
 */
final class JsonSafety
{
    public static function assertSafe(mixed $value, string $path, int $depth = 0): void
    {
        if ($depth > PayloadContract::MAX_DEPTH) {
            throw new InvalidArgumentException("Payload terlalu dalam pada {$path}.");
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException("Nilai {$path} bukan angka finite.");
            }

            return;
        }

        if (is_string($value)) {
            self::assertStringSafe($value, $path);

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    self::assertKeySafe($key, $path);
                }

                self::assertSafe($item, $path.'.'.$key, $depth + 1);
            }

            return;
        }

        throw new InvalidArgumentException(
            "Nilai {$path} bukan JSON-safe (".get_debug_type($value).'). '
            .'Payload tidak boleh memuat object, closure, atau RawJs.',
        );
    }

    public static function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Payload data mining harus JSON-safe: '.$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private static function assertKeySafe(string $key, string $path): void
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));
        $segments = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($segments as $segment) {
            if (in_array($segment, PayloadContract::FORBIDDEN_KEY_SEGMENTS, true)) {
                throw new InvalidArgumentException(
                    "Key {$path}.{$key} tidak diizinkan; payload data mining v2 data-only.",
                );
            }
        }

        foreach (['image', 'base64', 'png', 'svg'] as $needle) {
            if (str_starts_with($normalized, $needle) || str_ends_with($normalized, $needle)) {
                throw new InvalidArgumentException(
                    "Key {$path}.{$key} tidak diizinkan; payload data mining v2 data-only.",
                );
            }
        }
    }

    private static function assertStringSafe(string $value, string $path): void
    {
        $lower = strtolower($value);

        if (str_starts_with($lower, 'data:image/') || stripos($value, '<svg') !== false) {
            throw new InvalidArgumentException(
                "Nilai {$path} memuat gambar/base64; payload data mining v2 data-only.",
            );
        }

        if (str_starts_with($value, 'iVBORw0KGgo') || str_starts_with($value, 'PHN2Zy')) {
            throw new InvalidArgumentException(
                "Nilai {$path} memuat base64 gambar; payload data mining v2 data-only.",
            );
        }

        if (preg_match('/\.(png|svg)(\?.*)?$/i', $value) === 1) {
            throw new InvalidArgumentException(
                "Nilai {$path} terlihat seperti path gambar; payload data mining v2 data-only.",
            );
        }

        $length = strlen($value);

        if ($length >= 512 && $length <= 100_000
            && preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $value) === 1) {
            $classes = 0;

            foreach (['/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[+\/]/'] as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    $classes++;
                }
            }

            if ($classes >= 3) {
                throw new InvalidArgumentException(
                    "Nilai {$path} terlihat seperti base64; payload data mining v2 data-only.",
                );
            }
        }
    }
}
