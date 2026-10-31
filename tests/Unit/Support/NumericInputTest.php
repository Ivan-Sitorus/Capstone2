<?php

namespace Tests\Unit\Support;

use App\Filament\Forms\Components\NumericInput;
use Filament\Schemas\Components\StateCasts\NumberStateCast;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NumericInputTest extends TestCase
{
    /**
     * @return array<string, array{float, int, string}>
     */
    public static function canonicalValues(): array
    {
        return [
            'integer one' => [1.0, 0, '1'],
            'thousands' => [2500.0, 0, '2.500'],
            'three decimals' => [0.015, 3, '0,015'],
            'half' => [0.5, 3, '0,500'],
        ];
    }

    /**
     * @return array<string, array{float, int}>
     */
    public static function canonicalNumbers(): array
    {
        return array_map(
            fn (array $case): array => [$case[0], $case[1]],
            self::canonicalValues(),
        );
    }

    #[DataProvider('canonicalValues')]
    public function test_canonical_value_is_formatted_for_indonesian_display(float $value, int $precision, string $display): void
    {
        $this->assertSame($display, NumericInput::formatState($value, $precision));
        $this->assertSame($display, NumericInput::formatState((string) $value, $precision));
    }

    #[DataProvider('canonicalNumbers')]
    public function test_masked_display_round_trips_back_to_canonical_value(float $value, int $precision): void
    {
        $normalized = NumericInput::normalizeState(NumericInput::formatState($value, $precision));

        $this->assertEqualsWithDelta($value, $normalized, 0.0000001);
    }

    public function test_normalize_state_strips_thousands_and_converts_decimal_comma(): void
    {
        $this->assertSame(2500.0, NumericInput::normalizeState('2.500'));
        $this->assertSame(0.015, NumericInput::normalizeState('0,015'));
        $this->assertSame(1.0, NumericInput::normalizeState('1'));
        $this->assertSame(0.5, NumericInput::normalizeState('0,5'));
        $this->assertSame(-2500.0, NumericInput::normalizeState('-2.500'));
        $this->assertNull(NumericInput::normalizeState(''));
    }

    public function test_numeric_input_does_not_strip_the_decimal_point_during_hydration(): void
    {
        $input = NumericInput::quantity('quantity');
        $casts = $input->getStateCasts();

        $this->assertFalse(
            collect($casts)->contains(fn ($cast): bool => $cast instanceof NumberStateCast),
            'NumericInput must not register NumberStateCast: it strips every dot and turns 0.015 into 15.',
        );
        $this->assertFalse($input->hasStripCharacters());
        $this->assertTrue($input->isDehydrated());
    }
}
