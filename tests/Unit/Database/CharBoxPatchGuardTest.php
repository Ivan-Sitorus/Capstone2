<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use PHPUnit\Framework\TestCase;

/**
 * Fail-fast guard for the local turso/libsql CharBox patch.
 *
 * Without patches/turso-libsql-charbox-empty.patch, binding "" or "0" kills the
 * PHP process (Windows access violation / Rust capacity overflow). Composer
 * applies the patch from root extra.patches at install time. If somebody runs
 * `composer install --no-plugins`, removes the patch wiring, or the lock moves
 * turso/libsql to a release whose CharBox.php no longer matches, the driver
 * would ship unpatched. This test reads vendor/ directly (no FFI, no app boot)
 * so the normal suite fails instead.
 *
 * The hash pins the exact vendored file. When the patch or the pinned
 * turso/libsql version changes on purpose, update EXPECTED_SHA256 together
 * with patches/turso-libsql-charbox-empty.patch and re-run the suite.
 */
final class CharBoxPatchGuardTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    private const CHAR_BOX = 'vendor/turso/libsql/src/CharBox.php';

    /**
     * sha256 of vendor/turso/libsql/src/CharBox.php after applying
     * patches/turso-libsql-charbox-empty.patch on turso/libsql v0.2.5.
     */
    private const EXPECTED_SHA256 = 'cd193ac414200fb647375bcf6d921d574239110d84a6c5870d2499713b7256f5';

    public function test_vendored_charbox_contains_the_zero_length_null_check(): void
    {
        $path = self::ROOT.'/'.self::CHAR_BOX;

        self::assertFileExists(
            $path,
            'turso/libsql is not installed; run composer install (the CharBox patch is mandatory).',
        );

        $source = file_get_contents($path);

        self::assertIsString($source);
        self::assertSame(
            1,
            substr_count($source, 'if ($str !== null)'),
            'CharBox.php must contain the patched null check exactly once; '
            .'without it "" and "0" crash the PHP process. Is the composer patch applied?',
        );
        self::assertStringNotContainsString(
            'if ($str) {',
            $source,
            'CharBox.php still contains the unpatched `if ($str)` zero-length check.',
        );
    }

    public function test_vendored_charbox_hash_matches_the_patched_release(): void
    {
        $path = self::ROOT.'/'.self::CHAR_BOX;

        self::assertFileExists($path, 'turso/libsql is not installed; run composer install.');

        $hash = hash_file('sha256', $path);

        self::assertNotFalse($hash);
        self::assertSame(
            self::EXPECTED_SHA256,
            $hash,
            'vendor/turso/libsql/src/CharBox.php does not match the pinned patched file. '
            .'The lock may have moved turso/libsql, or the CharBox patch did not apply cleanly.',
        );
    }
}
