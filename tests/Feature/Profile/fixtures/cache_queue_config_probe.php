<?php

/**
 * Test-only probe: load profile-aware config arrays without Dotenv.
 *
 * A normal application boot loads `.env*`, and those values win over the
 * process environment. The repository `.env` pins CACHE_STORE and
 * QUEUE_CONNECTION, which would hide the per-profile defaults this probe
 * verifies. The probe therefore skips the framework bootstrap on purpose and
 * requires the config files directly with only the environment handed over by
 * the test process.
 */

use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

require __DIR__.'/../../../../vendor/autoload.php';

$basePath = dirname(__DIR__, 4);

$app = new Application($basePath);
Container::setInstance($app);

$profiles = require $basePath.'/config/profiles.php';
$cache = require $basePath.'/config/cache.php';
$queue = require $basePath.'/config/queue.php';
$session = require $basePath.'/config/session.php';
$database = require $basePath.'/config/database.php';

$cacheStore = is_string($cache['default']) ? $cache['default'] : null;
$queueConnection = is_string($queue['default']) ? $queue['default'] : null;

echo json_encode([
    'profile' => $profiles['active'],
    'database_default' => $database['default'],
    'database_connections' => array_keys($database['connections']),
    'cache' => [
        'default' => $cache['default'],
        'driver' => $cacheStore !== null ? ($cache['stores'][$cacheStore]['driver'] ?? null) : null,
        'database_connection' => $cache['stores']['database']['connection'] ?? null,
    ],
    'queue' => [
        'default' => $queue['default'],
        'driver' => $queueConnection !== null ? ($queue['connections'][$queueConnection]['driver'] ?? null) : null,
        'database_connection' => $queue['connections']['database']['connection'] ?? null,
    ],
    'session' => [
        'driver' => $session['driver'],
        'lifetime' => $session['lifetime'],
        'expire_on_close' => $session['expire_on_close'],
        'encrypt' => $session['encrypt'],
        'secure' => $session['secure'],
        'connection' => $session['connection'],
        'table' => $session['table'],
    ],
], JSON_THROW_ON_ERROR);
