<?php

declare(strict_types=1);

/**
 * Opt-in FFI smoke test for the vendored libSQL adapter + CharBox patch.
 *
 * NOT part of the default PHPUnit suite (it lives outside tests/ on purpose).
 * It needs a PHP build with FFI and FFI fully enabled:
 *
 *     php -d extension=ffi -d ffi.enable=true tools/turso/ffi-smoke.php
 *
 * Why: turso/libsql is FFI-only. When FFI is missing this script exits 0 with
 * a SKIP line before touching vendor/autoload.php, so a plain invocation does
 * not die inside the package's autoload hook.
 *
 * It creates a temporary file database, binds "0", "" (empty), "café" (UTF-8)
 * and "dGVzdDEyMw==" (base64-shaped ASCII) as TEXT through the vendored
 * adapter, then reads them back and asserts exact round-trip plus TEXT
 * storage. These are the values that used to crash CharBox or be misclassified
 * as BLOB.
 *
 * Exit codes: 0 = pass or skip, 1 = failure.
 */

if (!extension_loaded('ffi')) {
    fwrite(STDERR, "ffi-smoke: SKIP — ext-ffi is not loaded. Run: php -d extension=ffi -d ffi.enable=true tools/turso/ffi-smoke.php\n");
    exit(0);
}

$ffiEnable = strtolower(trim((string) ini_get('ffi.enable')));
if (!in_array($ffiEnable, ['1', 'on', 'yes', 'true'], true)) {
    fwrite(STDERR, "ffi-smoke: SKIP — ffi.enable is '{$ffiEnable}', expected full enable. Run: php -d extension=ffi -d ffi.enable=true tools/turso/ffi-smoke.php\n");
    exit(0);
}

// turso/libsql 0.2.5 uses implicit nullable parameters, deprecated on PHP 8.4+.
// They are not what this smoke test checks, so keep its output readable.
error_reporting(E_ALL & ~E_DEPRECATED);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Libsql\Laravel\Database\LibsqlDatabase;

$values = ['0', '', 'café', 'dGVzdDEyMw=='];
$path = tempnam(sys_get_temp_dir(), 'libsql-ffi-smoke-');

if ($path === false) {
    fwrite(STDERR, "ffi-smoke: FAIL — could not create a temporary database path.\n");
    exit(1);
}

$db = null;
$stmt = null;

try {
    $db = new LibsqlDatabase(['database' => $path]);
    $db->exec('CREATE TABLE smoke (id INTEGER PRIMARY KEY, v TEXT)');

    foreach ($values as $value) {
        $stmt = $db->prepare('INSERT INTO smoke (v) VALUES (?)');
        $stmt->bindValue(1, $value);
        $stmt->execute();
        $stmt = null;
    }

    $rows = $db->query('SELECT v, typeof(v) AS storage FROM smoke ORDER BY id');

    if (count($rows) !== count($values)) {
        throw new RuntimeException(sprintf('expected %d rows, got %d', count($values), count($rows)));
    }

    foreach ($values as $i => $expected) {
        $actual = $rows[$i]['v'] ?? null;
        $storage = $rows[$i]['storage'] ?? null;

        if ($actual !== $expected) {
            throw new RuntimeException(sprintf(
                'value %d did not round-trip: expected %s, got %s',
                $i,
                var_export($expected, true),
                var_export($actual, true),
            ));
        }

        if ($storage !== 'text') {
            throw new RuntimeException(sprintf(
                'value %d was stored as %s, expected text',
                $i,
                var_export($storage, true),
            ));
        }

        echo sprintf("ffi-smoke: %s => %s\n", var_export($expected, true), $storage);
    }

    echo "ffi-smoke: OK (".count($values)." values round-tripped as TEXT)\n";
    $exitCode = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'ffi-smoke: FAIL — '.$e->getMessage()."\n");
    $exitCode = 1;
} finally {
    $stmt = null;
    $db = null;
    unset($stmt, $db);
    gc_collect_cycles();

    foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

exit($exitCode);
