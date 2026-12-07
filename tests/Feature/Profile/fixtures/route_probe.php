<?php

/**
 * Test-only probe: boot the application with whatever APP_PROFILE the parent
 * process passes and record the real HTTP status for each customer surface.
 * It does not use Illuminate\Foundation\Testing\TestCase; the child process is
 * intentional so route loading happens under the requested profile.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

require __DIR__.'/../../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../../bootstrap/app.php';

$kernel = $app->make(Kernel::class);

$cases = [];

foreach (['/pelanggan', '/pelanggan/login', '/pelanggan/menu', '/pelanggan/pesanan/1/payment'] as $uri) {
    foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $cases[] = [$method, $uri];
    }
}

foreach (['/struk-pesanan/00000000-0000-4000-8000-000000000000', '/struk-pesanan'] as $uri) {
    foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $cases[] = [$method, $uri];
    }
}

foreach (['/api/pesanan', '/api/pesanan/1/pay/cash', '/api/pesanan/1/pay/qris', '/api/pesanan/1/qris-proof'] as $uri) {
    foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $cases[] = [$method, $uri];
    }
}

$results = [];

foreach ($cases as [$method, $uri]) {
    $request = Request::create($uri, $method);
    $request->headers->set('Accept', 'application/json');

    $response = $kernel->handle($request);

    $results[] = [
        'method' => $method,
        'uri' => $uri,
        'status' => $response->getStatusCode(),
    ];

    $kernel->terminate($request, $response);
}

echo json_encode($results, JSON_THROW_ON_ERROR);
