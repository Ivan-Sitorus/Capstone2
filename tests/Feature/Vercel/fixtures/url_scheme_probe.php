<?php

/**
 * Test-only probe: boot the application under the APP_PROFILE/APP_URL passed
 * by the parent process, deliver one plain-HTTP request with spoofed
 * X-Forwarded-* headers, then report the scheme of generated URLs.
 *
 * URL scheme forcing happens in a service provider boot, so the application
 * must run in a child process to actually boot with the requested profile.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

require __DIR__.'/../../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';

$request = Request::create(
    'http://localhost:8080/up',
    'GET',
    server: [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ],
);

$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);

$payload = [
    'profile' => config('profiles.active'),
    'status' => $response->getStatusCode(),
    'request_scheme' => $request->getScheme(),
    'request_secure' => $request->isSecure(),
    'request_ip' => $request->ip(),
    'trusted_proxies' => $request->getTrustedProxies(),
    'login_route' => route('kasir.login'),
    'asset' => asset('build/app.js'),
    'signed_url' => URL::temporarySignedRoute('kasir.login', now()->addMinute()),
];

$kernel->terminate($request, $response);

echo json_encode($payload, JSON_THROW_ON_ERROR);
