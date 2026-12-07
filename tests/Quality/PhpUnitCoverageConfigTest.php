<?php

declare(strict_types=1);

namespace Tests\Quality;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;
use Tools\Coverage\CoverageGate;

require_once __DIR__.'/../../tools/coverage/CoverageGate.php';

/**
 * Guards the PHPUnit coverage configuration introduced for P11-05 / A5b.
 *
 * Regression that matters: adding <coverage><report> to phpunit.xml or
 * phpunit.memory.xml makes PHPUnit collect coverage on every ordinary run
 * (slow, and warns without a driver). Reports therefore belong to
 * phpunit.coverage.xml only.
 */
final class PhpUnitCoverageConfigTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    public function test_everyday_configs_include_app_source_quality_suite_and_no_coverage_reports(): void
    {
        foreach (['phpunit.xml', 'phpunit.memory.xml'] as $file) {
            $xml = $this->load($file);

            self::assertSame('app', trim((string) $xml->source->include->directory), $file.' must measure app/');
            self::assertContains('Quality', $this->suiteNames($xml), $file.' must run tests/Quality');
            self::assertFalse(isset($xml->coverage->report), $file.' must not start coverage collection on ordinary runs');
        }
    }

    public function test_coverage_config_defines_critical_path_suite_reports_and_app_source(): void
    {
        $xml = $this->load('phpunit.coverage.xml');

        self::assertSame('app', trim((string) $xml->source->include->directory));
        self::assertSame(
            '.omo/evidence/testing/coverage/clover.xml',
            (string) $xml->coverage->report->clover['outputFile'],
        );
        self::assertSame(
            '.omo/evidence/testing/coverage/coverage.txt',
            (string) $xml->coverage->report->text['outputFile'],
        );
        self::assertSame(
            'html',
            $xml->coverage->report->html->getName(),
        );

        $critical = $this->suite($xml, 'CriticalPath');
        self::assertNotNull($critical, 'CriticalPath testsuite is required');

        $paths = $this->suitePaths($critical);

        self::assertContains('tests/Unit', $paths['include']);
        self::assertContains('tests/Feature', $paths['include']);

        foreach (['Architecture', 'Migrations', 'Seeding', 'Storage', 'Vercel', 'Vps'] as $excluded) {
            self::assertContains('tests/Feature/'.$excluded, $paths['exclude']);
        }

        foreach ([...$paths['include'], ...$paths['exclude']] as $path) {
            $absolute = self::ROOT.'/'.$path;
            self::assertTrue(
                is_dir($absolute) || is_file($absolute),
                sprintf('CriticalPath references a missing path: %s', $path),
            );
        }
    }

    public function test_coverage_config_keeps_the_memory_sqlite_database_contract(): void
    {
        $memory = $this->environment($this->load('phpunit.memory.xml'));
        $coverage = $this->environment($this->load('phpunit.coverage.xml'));

        foreach (['DB_CONNECTION', 'DB_DATABASE', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'] as $key) {
            self::assertSame($memory[$key] ?? null, $coverage[$key] ?? null, 'Coverage must not change test environment: '.$key);
        }

        self::assertSame('sqlite', $coverage['DB_CONNECTION']);
        self::assertSame(':memory:', $coverage['DB_DATABASE']);
    }

    public function test_critical_path_thresholds_select_existing_directories_at_eighty_percent(): void
    {
        self::assertSame(
            ['app/Actions', 'app/Services', 'app/Support', 'app/Http/Controllers'],
            array_keys(CoverageGate::DEFAULT_THRESHOLDS),
        );
        self::assertSame(80.0, CoverageGate::CRITICAL_THRESHOLD);

        foreach (CoverageGate::DEFAULT_THRESHOLDS as $directory => $minimum) {
            self::assertDirectoryExists(self::ROOT.'/'.$directory, $directory);
            self::assertGreaterThanOrEqual(80.0, $minimum, $directory.' budget must stay at the P11-05 floor');
        }
    }

    private function load(string $file): SimpleXMLElement
    {
        $path = self::ROOT.'/'.$file;
        self::assertFileExists($path);

        $xml = simplexml_load_file($path);

        self::assertNotFalse($xml, 'Could not parse '.$file);

        return $xml;
    }

    /**
     * @return list<string>
     */
    private function suiteNames(SimpleXMLElement $xml): array
    {
        $names = [];

        foreach ($xml->testsuites->testsuite as $suite) {
            $names[] = (string) $suite['name'];
        }

        return $names;
    }

    private function suite(SimpleXMLElement $xml, string $name): ?SimpleXMLElement
    {
        foreach ($xml->testsuites->testsuite as $suite) {
            if ((string) $suite['name'] === $name) {
                return $suite;
            }
        }

        return null;
    }

    /**
     * @return array{include: list<string>, exclude: list<string>}
     */
    private function suitePaths(SimpleXMLElement $suite): array
    {
        $paths = ['include' => [], 'exclude' => []];

        foreach ($suite->children() as $node) {
            $paths[$node->getName() === 'exclude' ? 'exclude' : 'include'][] = trim((string) $node);
        }

        return $paths;
    }

    /**
     * @return array<string, string>
     */
    private function environment(SimpleXMLElement $xml): array
    {
        $environment = [];

        foreach ($xml->php->env as $env) {
            $name = (string) $env['name'];

            if ($name !== '') {
                $environment[$name] = (string) $env['value'];
            }
        }

        return $environment;
    }
}
