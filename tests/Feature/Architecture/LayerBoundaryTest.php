<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Feature\Architecture\Support\SourceScanner;

/**
 * Layer boundary guards from the MinePOS plan §9.1 / P11-03.
 *
 * These are source scans, not reflection: PHP's tokenizer gives exact global
 * call / static call / member call information and ignores comments and
 * strings. Controllers and Filament rules are exact-count ratchets described
 * in tests/Feature/Architecture/baseline.php; rules without a baseline entry
 * must be at zero.
 *
 * Run:
 *   vendor/bin/phpunit --filter=LayerBoundaryTest
 */
final class LayerBoundaryTest extends TestCase
{
    /** @var list<string> */
    private const RULES = [
        'controllers.no_db_facade',
        'controllers.no_direct_model_writes',
        'controllers.no_business_calculations',
        'env.outside_config',
        'app_locator.controllers_services',
        'http_globals.services_actions',
        'filament.direct_db_or_model_writes',
        'transactions.http_filament_models',
    ];

    private const FIXTURES = 'tests/Feature/Architecture/Fixtures';

    private static SourceScanner $scanner;

    /** @var array<string, list<array{path: string, count: int, issue: string, reason: string}>> */
    private static array $baseline;

    public static function setUpBeforeClass(): void
    {
        self::$scanner = new SourceScanner(dirname(__DIR__, 3));

        /** @var array<string, list<array{path: string, count: int, issue: string, reason: string}>> $baseline */
        $baseline = require __DIR__.'/baseline.php';
        self::$baseline = $baseline;
    }

    public function test_controllers_do_not_use_the_db_facade(): void
    {
        $this->assertRule('controllers.no_db_facade', $this->collect(
            ['app/Http/Controllers'],
            static fn (string $file): array => self::$scanner->dbFacadeCalls($file),
        ));
    }

    public function test_controllers_do_not_write_models_directly(): void
    {
        $this->assertRule('controllers.no_direct_model_writes', $this->collect(
            ['app/Http/Controllers'],
            static fn (string $file): array => array_merge(
                self::$scanner->staticWriteCalls($file),
                self::$scanner->instanceWriteCalls($file),
            ),
        ));
    }

    public function test_controllers_do_not_calculate_business_amounts(): void
    {
        $this->assertRule('controllers.no_business_calculations', $this->collect(
            ['app/Http/Controllers'],
            static fn (string $file): array => self::$scanner->businessCalculationCalls($file),
        ));
    }

    public function test_env_reads_are_limited_to_config_bootstrap_and_the_allowlist(): void
    {
        // `bootstrap/` is allowed by the plan; `config/` is excluded by scope.
        // `tests/` is excluded on purpose: tests mutate process env directly.
        $this->assertRule('env.outside_config', $this->collect(
            ['app', 'routes', 'database', 'public', 'resources'],
            static fn (string $file): array => self::$scanner->envCalls($file),
        ));
    }

    public function test_controllers_and_services_do_not_use_the_app_locator(): void
    {
        $this->assertRule('app_locator.controllers_services', $this->collect(
            ['app/Http/Controllers', 'app/Services'],
            static fn (string $file): array => self::$scanner->globalCalls($file, ['app']),
        ));
    }

    public function test_services_and_actions_do_not_use_http_helpers_outside_the_http_adapters(): void
    {
        $this->assertRule('http_globals.services_actions', $this->collect(
            ['app/Services', 'app/Actions'],
            static fn (string $file): array => self::$scanner->httpGlobalCalls($file),
        ));
    }

    public function test_filament_resources_pages_and_tables_do_not_write_or_query_the_database(): void
    {
        $this->assertRule('filament.direct_db_or_model_writes', $this->collect(
            ['app/Filament/Resources', 'app/Filament/Pages', 'app/Filament/Tables'],
            static fn (string $file): array => array_merge(
                self::$scanner->dbFacadeCalls($file),
                self::$scanner->staticWriteCalls($file),
                self::$scanner->instanceWriteCalls($file),
            ),
        ));
    }

    public function test_http_filament_and_model_layers_do_not_open_transactions(): void
    {
        // Plan §9.1: an Action owns the transaction; a Service only when a use
        // case spans multiple tables. Controllers/Filament/Models never open one.
        $this->assertRule('transactions.http_filament_models', $this->collect(
            [
                'app/Http/Controllers',
                'app/Filament/Resources',
                'app/Filament/Pages',
                'app/Filament/Tables',
                'app/Models',
            ],
            static fn (string $file): array => self::$scanner->transactionCalls($file),
        ));
    }

    public function test_baseline_declares_every_guarded_rule(): void
    {
        $this->assertSame(
            self::RULES,
            array_keys(self::$baseline),
            'tests/Feature/Architecture/baseline.php must declare every guarded rule, including empty ones.',
        );
    }

    public function test_baseline_entries_are_documented_and_point_to_real_files(): void
    {
        $root = dirname(__DIR__, 3);
        $seen = [];

        foreach (self::RULES as $rule) {
            foreach (self::$baseline[$rule] as $entry) {
                $this->assertArrayHasKey('path', $entry, "{$rule} entry is missing a path.");
                $this->assertArrayHasKey('count', $entry, "{$rule} entry is missing a count.");
                $this->assertArrayHasKey('issue', $entry, "{$rule}:{$entry['path']} entry is missing an issue ID.");
                $this->assertArrayHasKey('reason', $entry, "{$rule}:{$entry['path']} entry is missing a reason.");

                $this->assertStringNotContainsString('\\', $entry['path'], 'Baseline paths use forward slashes.');
                $this->assertFalse(str_starts_with($entry['path'], '/'), 'Baseline paths are repository-relative.');
                $this->assertFileExists($root.'/'.$entry['path'], "{$rule} baseline points to a missing file.");
                $this->assertGreaterThanOrEqual(1, $entry['count'], "{$rule}:{$entry['path']} count must be positive.");
                $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9]*(?:-[A-Z0-9]+)+$/', $entry['issue'], 'Issue IDs look like A1-P1-2 or A3-CALC-01.');
                $this->assertGreaterThanOrEqual(20, strlen($entry['reason']), "{$rule}:{$entry['path']} needs a meaningful reason.");

                $key = $rule.'|'.$entry['path'];
                $this->assertArrayNotHasKey($key, $seen, "Duplicate baseline entry for {$rule}:{$entry['path']}.");
                $seen[$key] = true;
            }
        }
    }

    public function test_guards_detect_violations_in_the_fixture(): void
    {
        $fixture = self::FIXTURES.'/violating_controller.php.fixture';

        $this->assertNotSame([], self::$scanner->dbFacadeCalls($fixture), 'DB:: fixture was not detected.');
        $this->assertNotSame([], self::$scanner->staticWriteCalls($fixture), 'Static model write fixture was not detected.');
        $this->assertNotSame([], self::$scanner->instanceWriteCalls($fixture), 'Instance model write fixture was not detected.');
        $this->assertNotSame([], self::$scanner->businessCalculationCalls($fixture), 'Business calculation fixture was not detected.');
        $this->assertNotSame([], self::$scanner->globalCalls($fixture, ['app']), 'app() fixture was not detected.');
        $this->assertNotSame([], self::$scanner->httpGlobalCalls($fixture), 'HTTP helper fixture was not detected.');
        $this->assertNotSame([], self::$scanner->transactionCalls($fixture), 'Transaction fixture was not detected.');
        $this->assertCount(2, self::$scanner->envCalls($fixture), 'Both env() and \\env() must be detected.');
    }

    public function test_guards_ignore_comments_strings_and_non_global_calls(): void
    {
        $fixture = self::FIXTURES.'/clean_decoy.php.fixture';

        $this->assertSame([], self::$scanner->dbFacadeCalls($fixture));
        $this->assertSame([], self::$scanner->staticWriteCalls($fixture));
        $this->assertSame([], self::$scanner->instanceWriteCalls($fixture));
        $this->assertSame([], self::$scanner->businessCalculationCalls($fixture));
        $this->assertSame([], self::$scanner->globalCalls($fixture, ['app', 'env', 'request', 'session', 'response']));
        $this->assertSame([], self::$scanner->transactionCalls($fixture));
    }

    public function test_guards_distinguish_filament_page_self_save_from_model_writes(): void
    {
        $fixture = self::FIXTURES.'/filament_page.php.fixture';
        $writes = self::$scanner->instanceWriteCalls($fixture);

        $this->assertCount(2, $writes, 'Expected only $this->record->delete() and $record->save(); $this->save() is the page method.');
        $this->assertSame(['->delete', '->save'], array_column($writes, 'call'));
        $this->assertNotSame([], self::$scanner->dbFacadeCalls($fixture));
    }

    /**
     * @param  array<string, list<array{line: int, call: string}>>  $violations
     */
    private function assertRule(string $rule, array $violations): void
    {
        $this->assertArrayHasKey($rule, self::$baseline, "Baseline file must declare rule [{$rule}].");

        $expected = [];
        foreach (self::$baseline[$rule] as $entry) {
            $expected[$entry['path']] = $entry['count'];
        }
        ksort($expected);

        $actual = [];
        foreach ($violations as $file => $calls) {
            $actual[$file] = count($calls);
        }
        ksort($actual);

        if ($expected === $actual) {
            $this->addToAssertionCount(1);

            return;
        }

        $message = ["Architecture rule [{$rule}] failed.", '', 'Expected counts from baseline.php:'];

        if ($expected === []) {
            $message[] = '  (none)';
        } else {
            foreach ($expected as $file => $count) {
                $message[] = "  {$file} ({$count})";
            }
        }

        $message[] = '';
        $message[] = 'Actual violations:';

        if ($violations === []) {
            $message[] = '  (none)';
        } else {
            foreach ($violations as $file => $calls) {
                $message[] = "  {$file}";
                foreach ($calls as $call) {
                    $message[] = "    line {$call['line']}: {$call['call']}";
                }
            }
        }

        $message[] = '';
        $message[] = 'Fix a new violation instead of weakening the rule. If a violation is a reviewed exception,';
        $message[] = 'add/update tests/Feature/Architecture/baseline.php with an issue ID and reason.';
        $message[] = 'If a violation was fixed, remove or tighten its baseline entry.';

        $this->fail(implode(PHP_EOL, $message));
    }

    /**
     * @param  list<string>  $directories
     * @param  callable(string): list<array{line: int, call: string}>  $scan
     * @return array<string, list<array{line: int, call: string}>>
     */
    private function collect(array $directories, callable $scan): array
    {
        $violations = [];

        foreach (self::$scanner->phpFiles(...$directories) as $file) {
            $calls = $scan($file);

            if ($calls !== []) {
                $violations[$file] = $calls;
            }
        }

        ksort($violations);

        return $violations;
    }
}
