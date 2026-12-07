<?php

declare(strict_types=1);

namespace Tools\Coverage;

use InvalidArgumentException;
use RuntimeException;

/**
 * Evaluates a PHPUnit Clover report against the P11-05 critical-path budget.
 *
 * Only executable statements (`<line type="stmt">`) are counted, which is the
 * same unit PHPUnit reports as "Lines" in its coverage output. Method entries
 * carry no additional executable lines and are ignored on purpose.
 *
 * The four directories below are the selected backend critical path from
 * A4/P11-04: actions, services, support helpers, and HTTP controllers. Each
 * directory must reach 80% covered statements; partial directories with no
 * statements fail instead of silently passing.
 */
final class CoverageGate
{
    /** @var array<string, float> */
    public const DEFAULT_THRESHOLDS = [
        'app/Actions' => 80.0,
        'app/Services' => 80.0,
        'app/Support' => 80.0,
        'app/Http/Controllers' => 80.0,
    ];

    public const CRITICAL_THRESHOLD = 80.0;

    /**
     * @param  array<string, float>  $thresholds  relative directory => minimum line percentage
     * @return array{
     *     passed: bool,
     *     clover: string,
     *     directories: list<array{path: string, covered: int, total: int, percent: float|null, threshold: float, passed: bool, reason: string|null}>,
     *     critical: array{covered: int, total: int, percent: float|null, threshold: float, passed: bool}
     * }
     */
    public static function evaluate(string $cloverFile, array $thresholds = self::DEFAULT_THRESHOLDS): array
    {
        if ($thresholds === []) {
            throw new InvalidArgumentException('At least one coverage threshold is required.');
        }

        if (! is_file($cloverFile)) {
            throw new InvalidArgumentException(sprintf('Clover report not found: %s', $cloverFile));
        }

        $previousInternalErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($cloverFile);
        $loadErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previousInternalErrors);

        if ($xml === false) {
            $message = $loadErrors === [] ? 'unknown XML error' : trim($loadErrors[0]->message);

            throw new RuntimeException(sprintf('Could not parse Clover report %s: %s', $cloverFile, $message));
        }

        $counts = [];

        foreach (array_keys($thresholds) as $directory) {
            $counts[$directory] = ['covered' => 0, 'total' => 0];
        }

        foreach ($xml->xpath('//file') ?: [] as $file) {
            $relative = self::relativePath((string) $file['name']);
            $matched = [];

            foreach (array_keys($thresholds) as $directory) {
                if (self::belongsTo($relative, $directory)) {
                    $matched[] = $directory;
                }
            }

            if ($matched === []) {
                continue;
            }

            if (count($matched) > 1) {
                throw new RuntimeException(sprintf(
                    'File %s matches overlapping thresholds: %s',
                    $relative,
                    implode(', ', $matched),
                ));
            }

            $directory = $matched[0];

            foreach ($file->line as $line) {
                if ((string) $line['type'] !== 'stmt') {
                    continue;
                }

                $counts[$directory]['total']++;

                if ((int) $line['count'] > 0) {
                    $counts[$directory]['covered']++;
                }
            }
        }

        $directories = [];
        $passed = true;
        $criticalCovered = 0;
        $criticalTotal = 0;

        foreach ($thresholds as $directory => $threshold) {
            $covered = $counts[$directory]['covered'];
            $total = $counts[$directory]['total'];
            $rawPercent = $total > 0 ? $covered / $total * 100 : null;
            $percent = $rawPercent === null ? null : round($rawPercent, 2);
            $reason = null;

            if ($total === 0) {
                $reason = 'no executable statements found (missing or excluded source)';
                $directoryPassed = false;
            } else {
                $directoryPassed = $rawPercent >= $threshold;
            }

            $passed = $passed && $directoryPassed;
            $criticalCovered += $covered;
            $criticalTotal += $total;

            $directories[] = [
                'path' => $directory,
                'covered' => $covered,
                'total' => $total,
                'percent' => $percent,
                'threshold' => $threshold,
                'passed' => $directoryPassed,
                'reason' => $reason,
            ];
        }

        $criticalPercent = $criticalTotal > 0 ? round($criticalCovered / $criticalTotal * 100, 2) : null;
        $criticalPassed = $criticalTotal > 0 && ($criticalCovered / $criticalTotal * 100) >= self::CRITICAL_THRESHOLD;

        return [
            'passed' => $passed && $criticalPassed,
            'clover' => $cloverFile,
            'directories' => $directories,
            'critical' => [
                'covered' => $criticalCovered,
                'total' => $criticalTotal,
                'percent' => $criticalPercent,
                'threshold' => self::CRITICAL_THRESHOLD,
                'passed' => $criticalPassed,
            ],
        ];
    }

    private static function belongsTo(string $file, string $directory): bool
    {
        return $file === $directory || str_starts_with($file, $directory.'/');
    }

    private static function relativePath(string $name): string
    {
        $path = str_replace('\\', '/', $name);
        $cwd = str_replace('\\', '/', (string) getcwd());

        if ($cwd !== '' && str_starts_with($path, $cwd.'/')) {
            $path = substr($path, strlen($cwd) + 1);
        }

        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        // Clover generated in another checkout root (CI) still resolves by the
        // repository-relative `app/...` suffix.
        if (preg_match('#^(?:[A-Za-z]:/|/)#', $path) === 1) {
            $appPosition = strpos($path, '/app/');

            if ($appPosition !== false) {
                $path = substr($path, $appPosition + 1);
            }
        }

        return $path;
    }
}
