<?php

namespace Tests\Feature\Vps;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Static contract for the P5-05 scheduler/worker topology.
 *
 * Docker is not available in this environment, so this test parses the compose
 * file as text, extracts the VPS service blocks and their command arguments,
 * and asserts the topology contract. It does not start a container, run
 * `schedule:list` against a live VPS, or claim that the deployed stack is
 * healthy. The actual YAML parse is run separately with PyYAML and recorded in
 * `.omo/evidence/P5-05/summary.md`.
 */
class SchedulerWorkerTopologyTest extends TestCase
{
    /**
     * The complete VPS service set from P5-02.
     *
     * @var list<string>
     */
    private const SERVICES = [
        'app',
        'caddy',
        'worker',
        'mining-worker',
        'scheduler',
        'datamining',
    ];

    /**
     * The six retention/verification entries owned by P3-12.
     *
     * @var list<string>
     */
    private const SCHEDULED_COMMANDS = [
        'exports:cleanup',
        'stock:release-expired-reservations',
        'datamining:prune',
        'ops:prune',
        'qris:prune',
        'backup:verify',
    ];

    public function test_compose_service_set_is_exact_and_every_service_restarts(): void
    {
        $raw = $this->compose();
        $services = $this->services();

        $this->assertStringNotContainsString("\t", $raw, 'docker-compose.vps.yml must not use tabs.');
        $this->assertStringNotContainsString("\r", $raw, 'docker-compose.vps.yml must use LF line endings.');
        $this->assertStringStartsWith("name: minepos-vps\n", $raw);
        $this->assertSame(self::SERVICES, array_keys($services), 'Unexpected VPS service set.');

        foreach ($services as $name => $service) {
            $this->assertArrayHasKey('restart', $service['keys'], "Service [{$name}] has no restart policy.");
            $this->assertSame(
                'unless-stopped',
                $service['keys']['restart'],
                "Service [{$name}] must restart unless stopped.",
            );
        }

        // The PHP processes must share the same database/cache/queue contract.
        foreach (['app', 'worker', 'mining-worker', 'scheduler'] as $name) {
            $block = $this->serviceBlock($name);
            $this->assertMatchesRegularExpression(
                '/^ {8}<<: \*vps-php$/m',
                $block,
                "Service [{$name}] must reuse the vps-php image anchor.",
            );
            $this->assertMatchesRegularExpression(
                '/^ {12}<<: \*vps-app-env$/m',
                $block,
                "Service [{$name}] must reuse the shared VPS environment.",
            );
        }

        $env = $this->topLevelMapping('x-vps-app-env');

        $this->assertSame('vps', $env['APP_PROFILE']);
        $this->assertSame('sqlite', $env['DB_CONNECTION']);
        $this->assertSame('/data/database.sqlite', $env['DB_DATABASE']);
        $this->assertSame('database', $env['QUEUE_CONNECTION']);
        $this->assertSame('database', $env['SESSION_DRIVER']);
        $this->assertSame('database', $env['CACHE_STORE']);
        $this->assertSame('1900', $env['DB_QUEUE_RETRY_AFTER']);

        $this->assertSame(['host-proxy'], $this->serviceList($services['caddy'], 'profiles'));
        $this->assertSame(['mining'], $this->serviceList($services['datamining'], 'profiles'));
        $this->assertArrayNotHasKey('profiles', $services['scheduler']['keys'], 'The scheduler must always run.');
        $this->assertArrayNotHasKey('profiles', $services['worker']['keys'], 'The worker must always run.');
        $this->assertArrayNotHasKey('profiles', $services['mining-worker']['keys'], 'The mining worker must always run.');
    }

    public function test_exactly_one_scheduler_runs_schedule_work_and_never_schedule_run(): void
    {
        $raw = $this->compose();
        $services = $this->services();

        $schedulerCandidates = [];

        foreach ($services as $name => $service) {
            if (isset($service['keys']['command']) && str_contains($service['keys']['command'], 'schedule:work')) {
                $schedulerCandidates[] = $name;
            }
        }

        $this->assertSame(['scheduler'], $schedulerCandidates, 'Exactly one service may run schedule:work.');
        $this->assertSame(
            ['php', 'artisan', 'schedule:work'],
            $this->command('scheduler'),
            'The scheduler must run exactly `php artisan schedule:work`.',
        );

        $this->assertStringNotContainsString('schedule:run', $raw, 'No service may run or mention schedule:run.');
        $this->assertStringNotContainsString('schedule:list', $raw);

        $this->assertDoesNotMatchRegularExpression(
            '/^\s*(?:scale|replicas):/m',
            $raw,
            'The compose file must not scale the scheduler or any worker.',
        );

        $scheduler = $this->serviceBlock('scheduler');

        $this->assertDoesNotMatchRegularExpression(
            '/^ {8}deploy:/m',
            $scheduler,
            'The scheduler must not declare deploy replicas.',
        );
        $this->assertMatchesRegularExpression('/^ {8}depends_on:$/m', $scheduler);
        $this->assertMatchesRegularExpression('/^ {12}app:$/m', $scheduler);
        $this->assertMatchesRegularExpression('/^ {16}condition: service_healthy$/m', $scheduler);
        $this->assertMatchesRegularExpression(
            '/queue:work|schedule:work/',
            $scheduler,
        );
        $this->assertStringContainsString('minepos-data:/data', $scheduler);
        $this->assertStringContainsString('minepos-storage:/var/www/html/storage/app', $scheduler);
        $this->assertStringContainsString('/backups', $scheduler, 'backup:verify needs the backup bind mount.');
    }

    public function test_worker_and_mining_worker_commands_are_exact_and_retry_safe(): void
    {
        $this->assertSame(
            [
                'php',
                'artisan',
                'queue:work',
                '--queue=default,exports',
                '--tries=1',
                '--timeout=1800',
                '--sleep=2',
            ],
            $this->command('worker'),
            'The worker must consume default,exports with a 1800 second timeout.',
        );

        $this->assertSame(
            [
                'php',
                'artisan',
                'queue:work',
                '--queue=datamining',
                '--tries=1',
                '--timeout=900',
                '--sleep=2',
            ],
            $this->command('mining-worker'),
            'The mining worker must consume datamining with a 900 second timeout.',
        );

        foreach (['worker', 'mining-worker'] as $name) {
            $service = $this->services()[$name];
            $block = $this->serviceBlock($name);

            $this->assertSame('www-data', $service['keys']['user'], "Service [{$name}] must run as www-data.");
            $this->assertSame('unless-stopped', $service['keys']['restart']);
            $this->assertMatchesRegularExpression(
                '/^ {12}test: .*queue:work/m',
                $block,
                "Service [{$name}] healthcheck must verify the queue:work process.",
            );
            $this->assertStringContainsString('minepos-data:/data', $block);
            $this->assertMatchesRegularExpression('/^ {8}depends_on:$/m', $block);
            $this->assertMatchesRegularExpression('/^ {16}condition: service_healthy$/m', $block);
        }

        $this->assertStringContainsString(
            'minepos-storage:/var/www/html/storage/app',
            $this->serviceBlock('worker'),
            'The worker writes export artifacts to the shared storage volume.',
        );

        $retryAfter = (int) $this->topLevelMapping('x-vps-app-env')['DB_QUEUE_RETRY_AFTER'];

        $this->assertGreaterThan(
            1800,
            $retryAfter,
            'queue retry_after must exceed the 1800 second export timeout.',
        );
        $this->assertGreaterThan(
            900,
            $retryAfter,
            'queue retry_after must exceed the 900 second datamining timeout.',
        );
        $this->assertStringContainsString(
            "env('DB_QUEUE_RETRY_AFTER', 1900)",
            (string) file_get_contents($this->projectPath('config/queue.php')),
            'config/queue.php must read the compose retry_after value.',
        );
    }

    public function test_p3_12_schedule_commands_exist_once_and_are_not_duplicated_in_compose(): void
    {
        $console = (string) file_get_contents($this->projectPath('routes/console.php'));

        preg_match_all("/Schedule::command\\(\\s*'([^']+)'/", $console, $matches);

        $commands = $matches[1];
        $expected = self::SCHEDULED_COMMANDS;

        sort($commands);
        sort($expected);

        $this->assertSame($expected, $commands, 'P3-12 must register exactly the six scheduled commands.');
        $this->assertCount(6, array_unique($commands), 'No scheduled command may be registered twice.');

        foreach (self::SCHEDULED_COMMANDS as $scheduled) {
            $this->assertSame(
                1,
                substr_count($console, "Schedule::command('{$scheduled}')"),
                "Command [{$scheduled}] must be registered exactly once in routes/console.php.",
            );
        }

        $this->assertStringContainsString("'backup:verify'", $console, 'P5-09 backup:verify must stay scheduled.');

        $schedulerArgs = $this->command('scheduler');

        foreach ($this->services() as $name => $service) {
            if (! isset($service['keys']['command'])) {
                continue;
            }

            $args = $this->command($name);

            foreach (self::SCHEDULED_COMMANDS as $scheduled) {
                foreach ($args as $argument) {
                    $this->assertStringNotContainsString(
                        $scheduled,
                        $argument,
                        "Service [{$name}] must not duplicate the P3-12 schedule for [{$scheduled}].",
                    );
                }
            }

            if ($name !== 'scheduler') {
                $this->assertNotContains('schedule:work', $args, "Only the scheduler may run schedule:work ([{$name}]).");
            }
        }

        $this->assertSame(['php', 'artisan', 'schedule:work'], $schedulerArgs);
    }

    /**
     * @return array<string, array{keys: array<string, string>, block: list<string>}>
     */
    private function services(): array
    {
        $services = [];
        $current = null;
        $inside = false;

        foreach ($this->lines() as $line) {
            if (! $inside) {
                if ($line['indent'] === 0 && $line['text'] === 'services:') {
                    $inside = true;
                }

                continue;
            }

            if ($line['indent'] === 0) {
                break;
            }

            if ($line['indent'] === 4) {
                if (preg_match('/^([A-Za-z0-9_.-]+):$/', $line['text'], $matches) !== 1) {
                    throw new RuntimeException('Unexpected services entry: '.$line['text']);
                }

                $current = $matches[1];
                $services[$current] = ['keys' => [], 'block' => []];

                continue;
            }

            if ($current === null) {
                throw new RuntimeException('Service content before the first service name.');
            }

            $services[$current]['block'][] = $line;

            if ($line['indent'] !== 8) {
                continue;
            }

            if (str_starts_with($line['text'], '<<:')) {
                // Compose merge key: `<<: *vps-php`.
                $services[$current]['keys']['<<'] = $this->scalar(substr($line['text'], 3));

                continue;
            }

            if (preg_match('/^([A-Za-z0-9_.-]+):(?:\s+(.*))?$/', $line['text'], $matches) !== 1) {
                throw new RuntimeException('Unsupported service key: '.$line['text']);
            }

            $services[$current]['keys'][$matches[1]] = $this->scalar($matches[2] ?? '');
        }

        return $services;
    }

    private function serviceBlock(string $name): string
    {
        $services = $this->services();

        $this->assertArrayHasKey($name, $services, "Compose service [{$name}] is missing.");

        return implode("\n", array_map(
            static fn (array $line): string => str_repeat(' ', $line['indent']).$line['text'],
            $services[$name]['block'],
        ));
    }

    /**
     * @param  array{keys: array<string, string>, block: list<string>}  $service
     * @return list<string>
     */
    private function serviceList(array $service, string $key): array
    {
        $items = [];
        $currentKey = null;

        foreach ($service['block'] as $line) {
            if ($line['indent'] === 8) {
                $currentKey = str_ends_with($line['text'], ':') ? rtrim($line['text'], ':') : null;

                continue;
            }

            if ($currentKey === $key && $line['indent'] === 12 && str_starts_with($line['text'], '- ')) {
                $items[] = $this->scalar(substr($line['text'], 2));
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function command(string $name): array
    {
        $services = $this->services();

        $this->assertArrayHasKey($name, $services, "Compose service [{$name}] is missing.");
        $this->assertArrayHasKey('command', $services[$name]['keys'], "Service [{$name}] has no command.");

        $raw = trim($services[$name]['keys']['command']);

        $this->assertStringStartsWith('[', $raw, "Service [{$name}] command must be a flow sequence.");
        $this->assertStringEndsWith(']', $raw, "Service [{$name}] command must be a flow sequence.");

        $inner = trim(substr($raw, 1, -1));
        $arguments = [];
        $buffer = '';
        $quote = null;

        for ($position = 0; $position < strlen($inner); $position++) {
            $character = $inner[$position];

            if ($quote !== null) {
                $buffer .= $character;

                if ($character === $quote && ($position === 0 || $inner[$position - 1] !== '\\')) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                $buffer .= $character;

                continue;
            }

            if ($character === ',') {
                $arguments[] = $this->scalar(trim($buffer));
                $buffer = '';

                continue;
            }

            $buffer .= $character;
        }

        $this->assertNull($quote, "Service [{$name}] command has an unterminated string.");
        $arguments[] = $this->scalar(trim($buffer));

        return $arguments;
    }

    /**
     * @return array<string, string>
     */
    private function topLevelMapping(string $key): array
    {
        $values = [];
        $inside = false;

        foreach ($this->lines() as $line) {
            if (! $inside) {
                if ($line['indent'] === 0 && preg_match('/^'.preg_quote($key, '/').':(?:\s+&[A-Za-z0-9_.-]+)?$/', $line['text']) === 1) {
                    $inside = true;
                }

                continue;
            }

            if ($line['indent'] === 0) {
                break;
            }

            if ($line['indent'] !== 4) {
                continue;
            }

            if (preg_match('/^([A-Za-z0-9_.-]+):(?:\s+(.*))?$/', $line['text'], $matches) !== 1) {
                throw new RuntimeException('Unsupported top-level mapping value: '.$line['text']);
            }

            $values[$matches[1]] = $this->scalar($matches[2] ?? '');
        }

        $this->assertNotSame([], $values, "Compose top-level block [{$key}] is missing.");

        return $values;
    }

    /**
     * @return list<array{indent: int, text: string}>
     */
    private function lines(): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $this->compose()) ?: [] as $raw) {
            if (trim($raw) === '' || preg_match('/^\s*#/', $raw) === 1) {
                continue;
            }

            $indent = strlen($raw) - strlen(ltrim($raw, ' '));

            $lines[] = [
                'indent' => $indent,
                'text' => rtrim(substr($raw, $indent)),
            ];
        }

        return $lines;
    }

    private function scalar(string $raw): string
    {
        $raw = trim($raw);

        if (preg_match('/^\'(.*)\'$/s', $raw, $matches) === 1) {
            return str_replace("''", "'", $matches[1]);
        }

        if (preg_match('/^"(.*)"$/s', $raw, $matches) === 1) {
            $decoded = json_decode($raw, true);

            return is_string($decoded) ? $decoded : stripcslashes($matches[1]);
        }

        return $raw;
    }

    private function compose(): string
    {
        return (string) file_get_contents($this->projectPath('docker-compose.vps.yml'));
    }

    private function projectPath(string $relative): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
