<?php

declare(strict_types=1);

namespace Tests\Quality;

use PHPUnit\Framework\TestCase;
use Tools\Coverage\CoverageGate;

require_once __DIR__.'/../../tools/coverage/CoverageGate.php';

/**
 * Contract tests for tools/coverage/check-coverage.php (P11-05 / A5b).
 *
 * The gate is deliberately tested against synthetic Clover XML so that a
 * missing driver, a slow suite, or a local database can never hide a broken
 * threshold calculation. Real percentages are recorded in .omo/evidence/A5b.
 */
final class CoverageGateTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_all_critical_directories_at_or_above_eighty_percent_pass(): void
    {
        $clover = $this->clover([
            'app/Actions/ChooseCashAction.php' => [4, 4],
            'app/Services/OrderProcessingService.php' => [5, 4],
            'app/Support/BusinessTime.php' => [10, 10],
            'app/Http/Controllers/Cashier/CashierOrderController.php' => [5, 5],
        ]);

        $result = CoverageGate::evaluate($clover);

        self::assertTrue($result['passed']);
        self::assertSame(['app/Actions', 'app/Services', 'app/Support', 'app/Http/Controllers'], array_column($result['directories'], 'path'));
        self::assertSame(80.0, $result['directories'][1]['percent']);
        self::assertSame(23, $result['critical']['covered']);
        self::assertSame(24, $result['critical']['total']);
        self::assertSame(95.83, $result['critical']['percent']);
        self::assertTrue($result['critical']['passed']);
    }

    public function test_any_directory_below_eighty_percent_fails_even_when_aggregate_is_high(): void
    {
        $clover = $this->clover([
            'app/Actions/ChooseCashAction.php' => [5, 3],
            'app/Services/OrderProcessingService.php' => [5, 5],
            'app/Support/BusinessTime.php' => [5, 5],
            'app/Http/Controllers/Cashier/CashierOrderController.php' => [5, 5],
        ]);

        $result = CoverageGate::evaluate($clover);

        self::assertFalse($result['passed']);
        self::assertSame(60.0, $result['directories'][0]['percent']);
        self::assertFalse($result['directories'][0]['passed']);
        self::assertSame(90.0, $result['critical']['percent']);
        self::assertTrue($result['critical']['passed'], 'The aggregate alone must not decide the gate.');
    }

    public function test_missing_directory_fails_instead_of_silently_passing(): void
    {
        $clover = $this->clover([
            'app/Actions/ChooseCashAction.php' => [5, 5],
        ]);

        $result = CoverageGate::evaluate($clover);

        self::assertFalse($result['passed']);
        self::assertNull($result['directories'][1]['percent']);
        self::assertFalse($result['directories'][1]['passed']);
        self::assertSame('no executable statements found (missing or excluded source)', $result['directories'][1]['reason']);
        self::assertSame(100.0, $result['critical']['percent'], 'Aggregate only covers files that were present.');
        self::assertTrue($result['critical']['passed'], 'Missing directories must be caught by the per-directory gate.');
    }

    public function test_method_entries_are_not_counted_as_executable_lines(): void
    {
        $clover = $this->clover([
            'app/Actions/ChooseCashAction.php' => [4, 4],
            'app/Services/OrderProcessingService.php' => [5, 5],
            'app/Support/BusinessTime.php' => [5, 5],
            'app/Http/Controllers/Cashier/CashierOrderController.php' => [5, 5],
        ], methodLinesPerFile: 100);

        $result = CoverageGate::evaluate($clover);

        self::assertTrue($result['passed']);
        self::assertSame(19, $result['critical']['total']);
        self::assertSame(100.0, $result['critical']['percent']);
    }

    public function test_absolute_windows_paths_and_nested_directories_resolve_relative_to_app(): void
    {
        $clover = $this->clover([
            'C:\build\repo\app\Actions\Nested\ChooseCashAction.php' => [5, 5],
            'C:\build\repo\app\Services\Nested\OrderProcessingService.php' => [5, 4],
            'C:\build\repo\app\Support\Nested\BusinessTime.php' => [5, 5],
            'C:\build\repo\app\Http\Controllers\Nested\CashierOrderController.php' => [5, 5],
        ]);

        $result = CoverageGate::evaluate($clover);

        self::assertTrue($result['passed']);
        self::assertSame(20, $result['critical']['total']);
        self::assertSame(95.0, $result['critical']['percent']);
    }

    public function test_files_outside_the_critical_path_do_not_count(): void
    {
        $clover = $this->clover([
            'app/Actions/ChooseCashAction.php' => [5, 5],
            'app/Services/OrderProcessingService.php' => [5, 5],
            'app/Support/BusinessTime.php' => [5, 5],
            'app/Http/Controllers/Cashier/CashierOrderController.php' => [5, 5],
            'app/Models/Order.php' => [100, 0],
            'tests/Unit/Support/BusinessTimeTest.php' => [100, 100],
        ]);

        $result = CoverageGate::evaluate($clover);

        self::assertTrue($result['passed']);
        self::assertSame(20, $result['critical']['total']);
    }

    public function test_missing_clover_report_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CoverageGate::evaluate(sys_get_temp_dir().'/minepos-missing-clover.xml');
    }

    /**
     * @param  array<string, array{0: int, 1: int}>  $files  file => [statements, covered]
     */
    private function clover(array $files, int $methodLinesPerFile = 1): string
    {
        $xml = ['<?xml version="1.0" encoding="UTF-8"?>', '<coverage generated="0">', '<project timestamp="0">'];

        foreach ($files as $name => [$statements, $covered]) {
            $xml[] = '<file name="'.htmlspecialchars($name, ENT_XML1).'">';

            for ($line = 1; $line <= $statements; $line++) {
                $xml[] = sprintf('<line num="%d" type="stmt" count="%d"/>', $line, $line <= $covered ? 1 : 0);
            }

            for ($line = 10_000; $line < 10_000 + $methodLinesPerFile; $line++) {
                $xml[] = sprintf('<line num="%d" type="method" count="0"/>', $line);
            }

            $xml[] = '</file>';
        }

        $xml[] = '</project>';
        $xml[] = '</coverage>';

        $file = tempnam(sys_get_temp_dir(), 'minepos-coverage-');
        self::assertNotFalse($file);
        file_put_contents($file, implode(PHP_EOL, $xml));
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
