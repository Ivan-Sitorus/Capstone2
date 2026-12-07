<?php

declare(strict_types=1);

use Tools\Coverage\CoverageGate;

require __DIR__.'/CoverageGate.php';

$arguments = array_slice($argv, 1);
$json = in_array('--json', $arguments, true);
$paths = array_values(array_filter(
    $arguments,
    static fn (string $argument): bool => ! str_starts_with($argument, '--'),
));

$clover = $paths[0] ?? '.omo/evidence/testing/coverage/clover.xml';

try {
    $result = CoverageGate::evaluate($clover);
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf('coverage: BLOCKED — %s%s', $exception->getMessage(), PHP_EOL));
    exit(2);
}

if ($json) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
} else {
    printf('Backend critical-path coverage: %s%s', $result['clover'], PHP_EOL);
    printf('%-28s %10s %14s %8s  %s%s', 'Directory', 'Lines', 'Covered/Total', 'Min', 'Result', PHP_EOL);

    foreach ($result['directories'] as $directory) {
        $percent = $directory['percent'] === null ? 'n/a' : sprintf('%.2f%%', $directory['percent']);

        printf(
            '%-28s %10s %14s %7.1f%%  %s%s',
            $directory['path'],
            $percent,
            sprintf('%d/%d', $directory['covered'], $directory['total']),
            $directory['threshold'],
            $directory['passed'] ? 'PASS' : 'FAIL',
            $directory['reason'] === null ? '' : ' ('.$directory['reason'].')',
        );
        echo PHP_EOL;
    }

    $critical = $result['critical'];

    printf(
        '%-28s %10s %14s %7.1f%%  %s%s',
        'critical path (all four)',
        $critical['percent'] === null ? 'n/a' : sprintf('%.2f%%', $critical['percent']),
        sprintf('%d/%d', $critical['covered'], $critical['total']),
        $critical['threshold'],
        $critical['passed'] ? 'PASS' : 'FAIL',
        PHP_EOL,
    );

    printf('%sBackend critical-path coverage gate: %s%s', PHP_EOL, $result['passed'] ? 'PASS' : 'FAIL', PHP_EOL);
}

exit($result['passed'] ? 0 : 1);
