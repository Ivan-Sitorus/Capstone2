<?php

namespace Tests\Unit;

use App\Support\DataminingParameters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DataminingParametersTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function selectionCases(): array
    {
        return [
            'no filter' => [[], 'Semua'],
            'menu selection' => [['menu_ids' => [1, 2, 3]], '3 menu'],
            'ingredient selection' => [['ingredient_ids' => [4]], '1 bahan baku'],
            'legacy run without ids' => [['date_from' => '2026-01-01'], 'Semua'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    #[DataProvider('selectionCases')]
    public function test_selection_label_describes_the_stored_parameters(array $parameters, string $expected): void
    {
        $this->assertSame($expected, DataminingParameters::selectionLabel($parameters));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function horizonCases(): array
    {
        return [
            'explicit seven days' => [['horizon_days' => 7], '7 hari'],
            'numeric string from json' => [['horizon_days' => '1'], '1 hari'],
            'legacy run falls back to two days' => [[], '2 hari'],
            'out of range falls back to two days' => [['horizon_days' => 99], '2 hari'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    #[DataProvider('horizonCases')]
    public function test_horizon_label_uses_the_t16_default_for_legacy_runs(array $parameters, string $expected): void
    {
        $this->assertSame($expected, DataminingParameters::horizonLabel($parameters));
    }
}
