<?php

/**
 * Test-only probe: boot the application with the environment/profile supplied
 * by the parent (including APP_ENV=production), optionally migrate an isolated
 * in-memory SQLite database, then send real requests through the HTTP kernel.
 *
 * The child process is intentional: internal cron routes are registered only
 * in production, so an in-process test that boots in the testing environment
 * cannot observe the real route table.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';

$app->make(ConsoleKernel::class)->bootstrap();

// A dedicated channel lets the parent assert that no request header value or
// secret is written to the logs.
$logPath = getenv('CRON_PROBE_LOG');

if (is_string($logPath) && $logPath !== '') {
    config([
        'logging.default' => 'cron-probe',
        'logging.channels.cron-probe' => [
            'driver' => 'single',
            'path' => $logPath,
            'level' => 'debug',
            'replace_placeholders' => true,
        ],
    ]);

    // Drop channels that may have been resolved during console bootstrap so
    // every subsequent log line goes to the probe file the parent inspects.
    $app->make('log')->forgetChannel('stack');
    $app->make('log')->forgetChannel('cron-probe');
}

if (getenv('CRON_PROBE_MIGRATE') === '1') {
    Artisan::call('migrate', ['--force' => true]);
}

$secret = getenv('CRON_PROBE_SECRET');
$secret = is_string($secret) ? $secret : '';

$cases = [
    ['missing', 'GET', '/api/internal/cron/schedule', []],
    ['wrong-header', 'GET', '/api/internal/cron/schedule', ['X-Cron-Secret' => 'wrong-'.$secret]],
    ['wrong-bearer', 'GET', '/api/internal/cron/schedule', ['Authorization' => 'Bearer wrong-'.$secret]],
    ['correct-header-schedule', 'GET', '/api/internal/cron/schedule', ['X-Cron-Secret' => $secret]],
    ['correct-bearer-schedule', 'GET', '/api/internal/cron/schedule', ['Authorization' => 'Bearer '.$secret]],
    ['correct-header-queue', 'GET', '/api/internal/cron/queue', ['X-Cron-Secret' => $secret]],
    ['correct-header-schedule-post', 'POST', '/api/internal/cron/schedule', ['X-Cron-Secret' => $secret]],
];

// Logging tests only need requests rejected before any Artisan command runs;
// skipping the accepted cases keeps those probes fast.
if (getenv('CRON_PROBE_CASES') === 'rejected') {
    $cases = array_slice($cases, 0, 3);
}

$kernel = $app->make(HttpKernel::class);

$results = [];

foreach ($cases as [$name, $method, $uri, $headers]) {
    $request = Request::create($uri, $method);
    $request->headers->set('Accept', 'application/json');

    foreach ($headers as $header => $value) {
        $request->headers->set($header, $value);
    }

    $response = $kernel->handle($request);

    $result = [
        'name' => $name,
        'method' => $method,
        'uri' => $uri,
        'status' => $response->getStatusCode(),
    ];

    if ($response->getStatusCode() >= 500) {
        $result['body'] = substr((string) $response->getContent(), 0, 500);
    }

    $results[] = $result;

    $kernel->terminate($request, $response);
}

echo json_encode($results, JSON_THROW_ON_ERROR);
