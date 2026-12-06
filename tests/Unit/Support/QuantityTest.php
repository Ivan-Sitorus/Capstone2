<?php

namespace Tests\Unit\Support;

use App\Support\Quantity;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuantityTest extends TestCase
{
    public function test_constants_match_decimal_10_3(): void
    {
        $this->assertSame(3, Quantity::SCALE);
        $this->assertSame(7, Quantity::MAX_INTEGER_DIGITS);
        $this->assertSame('9999999.999', Quantity::MAX);
        $this->assertSame('-9999999.999', Quantity::MIN);
    }

    /**
     * @return array<string, array{string|int|float, string}>
     */
    public static function normalizedValues(): array
    {
        return [
            'integer' => [1, '1.000'],
            'zero integer' => [0, '0.000'],
            'float' => [2.5, '2.500'],
            'numeric string' => ['7', '7.000'],
            'fraction string' => ['2.5', '2.500'],
            'already canonical' => ['1.234', '1.234'],
            'leading plus' => ['+1.5', '1.500'],
            'leading zeros' => ['0002.5000', '2.500'],
            'negative zero string' => ['-0.000', '0.000'],
            'negative zero float' => [-0.0, '0.000'],
        ];
    }

    #[DataProvider('normalizedValues')]
    public function test_normalize_and_format_produce_three_decimal_canonical_strings(
        string|int|float $value,
        string $expected,
    ): void {
        $this->assertSame($expected, Quantity::normalize($value));
        $this->assertSame($expected, Quantity::format($value));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function halfUpCases(): array
    {
        return [
            'below half' => ['1.2344', '1.234'],
            'exact half' => ['1.2345', '1.235'],
            'above half' => ['1.2349', '1.235'],
            'negative below half' => ['-1.2344', '-1.234'],
            'negative exact half' => ['-1.2345', '-1.235'],
            'negative above half' => ['-1.2349', '-1.235'],
            'small positive half' => ['0.0005', '0.001'],
            'small negative half' => ['-0.0005', '-0.001'],
            'small below half' => ['0.0004', '0.000'],
        ];
    }

    #[DataProvider('halfUpCases')]
    public function test_normalize_rounds_half_up_away_from_zero(string $value, string $expected): void
    {
        $this->assertSame($expected, Quantity::normalize($value));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function truncationCases(): array
    {
        return [
            'positive drops digits' => ['1.2349', '1.234'],
            'negative truncates toward zero' => ['-1.2349', '-1.234'],
            'positive below half' => ['0.0009', '0.000'],
            'negative below half' => ['-0.0009', '0.000'],
            'pads missing decimals' => ['1.2', '1.200'],
            'max with extra decimal' => ['9999999.9999', '9999999.999'],
        ];
    }

    #[DataProvider('truncationCases')]
    public function test_truncate_drops_extra_digits_toward_zero(string $value, string $expected): void
    {
        $this->assertSame($expected, Quantity::truncate($value));
    }

    public function test_add_is_exact_for_decimal_tenths(): void
    {
        $this->assertSame('0.300', Quantity::add(0.1, 0.2));
        $this->assertSame('0.300', Quantity::add('0.1', '0.2'));
        $this->assertSame('0.300', Quantity::add('0.100', '0.200'));
        $this->assertSame('0.300', Quantity::add(0.1 + 0.2, '0.000'));
    }

    public function test_add_and_sub_keep_signs_and_normalize_negative_zero(): void
    {
        $this->assertSame('-0.050', Quantity::add('-0.100', '0.050'));
        $this->assertSame('-0.300', Quantity::add('-0.100', '-0.200'));
        $this->assertSame('0.600', Quantity::sub('1.000', '0.400'));
        $this->assertSame('-0.100', Quantity::sub('0.100', '0.200'));
        $this->assertSame('0.000', Quantity::add('-0.100', '0.100'));
        $this->assertSame('0.000', Quantity::sub('0.100', '0.100'));
        $this->assertSame('0.000', Quantity::add('-0.000', '0.000'));
    }

    public function test_compare_and_equals_use_decimal_strings_not_float_equality(): void
    {
        $floatSum = 0.1 + 0.2;

        $this->assertTrue($floatSum !== 0.3, 'Float biner 0.1 + 0.2 memang tidak identik dengan 0.3.');
        $this->assertTrue(Quantity::equals($floatSum, 0.3));
        $this->assertTrue(Quantity::equals('0.1', '0.100'));
        $this->assertSame(0, Quantity::compare('0.1', '0.100'));
        $this->assertSame(0, Quantity::compare($floatSum, '0.300'));
        $this->assertSame(1, Quantity::compare('0.101', '0.100'));
        $this->assertSame(-1, Quantity::compare('-0.101', '-0.100'));
        $this->assertSame(1, Quantity::compare('-1.000', '-2.000'));
    }

    public function test_zero_and_negative_helpers(): void
    {
        $this->assertTrue(Quantity::isZero('0.000'));
        $this->assertTrue(Quantity::isZero('-0.000'));
        $this->assertTrue(Quantity::isZero('0.0004'));
        $this->assertTrue(Quantity::isZero('-0.0004'));
        $this->assertFalse(Quantity::isZero('0.001'));

        $this->assertTrue(Quantity::isNegative('-0.001'));
        $this->assertTrue(Quantity::isNegative('-0.0005'));
        $this->assertFalse(Quantity::isNegative('-0.0004'));
        $this->assertFalse(Quantity::isNegative('0.000'));
        $this->assertFalse(Quantity::isNegative('0.001'));

        $this->assertTrue(Quantity::isPositive('0.001'));
        $this->assertFalse(Quantity::isPositive('0.000'));
        $this->assertFalse(Quantity::isPositive('-0.001'));
    }

    public function test_min_and_max_return_canonical_values(): void
    {
        $this->assertSame('-2.000', Quantity::min('-1.000', '-2.000'));
        $this->assertSame('1.000', Quantity::max('1.000', '-2.000'));
        $this->assertSame('0.000', Quantity::min('0.000', '-0.000'));
        $this->assertSame('0.500', Quantity::max('0.5', '0.500'));
    }

    public function test_max_boundary_is_accepted_and_rounds_down_to_it(): void
    {
        $this->assertSame(Quantity::MAX, Quantity::normalize(Quantity::MAX));
        $this->assertSame(Quantity::MAX, Quantity::normalize(9999999.999));
        $this->assertSame(Quantity::MIN, Quantity::normalize(Quantity::MIN));
        $this->assertSame(Quantity::MAX, Quantity::normalize('9999999.9994'));
        $this->assertSame(Quantity::MAX, Quantity::truncate('9999999.9999'));
        $this->assertSame(Quantity::MAX, Quantity::add('9999999.998', '0.001'));
        $this->assertSame(Quantity::MIN, Quantity::sub('-9999999.998', '0.001'));
    }

    public function test_values_outside_decimal_10_3_are_rejected(): void
    {
        $values = [
            'positive overflow' => '10000000',
            'negative overflow' => '-10000000',
            'positive rounds to overflow' => '9999999.9995',
            'negative rounds to overflow' => '-9999999.9995',
            'php int max' => PHP_INT_MAX,
        ];

        foreach ($values as $label => $value) {
            try {
                Quantity::normalize($value);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('decimal(10,3)', $exception->getMessage(), $label);

                continue;
            }

            $this->fail("Nilai [{$label}] seharusnya ditolak.");
        }
    }

    public function test_arithmetic_overflow_is_rejected(): void
    {
        $operations = [
            'add above max' => fn (): string => Quantity::add('9999999.999', '0.001'),
            'add below min' => fn (): string => Quantity::add('-9999999.999', '-0.001'),
            'sub below min' => fn (): string => Quantity::sub('-9999999.999', '0.001'),
        ];

        foreach ($operations as $label => $operation) {
            try {
                $operation();
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('decimal(10,3)', $exception->getMessage(), $label);

                continue;
            }

            $this->fail("Operasi [{$label}] seharusnya ditolak.");
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidStrings(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['   '],
            'text' => ['abc'],
            'comma decimal' => ['1,5'],
            'thousands separator' => ['1.000.000'],
            'exponent string' => ['1e3'],
            'hex' => ['0x10'],
            'underscore' => ['1_000'],
            'trailing dot' => ['1.'],
            'dot only' => ['.'],
            'leading dot' => ['.5'],
            'double sign' => ['--1'],
            'multiple dots' => ['1.2.3'],
            'inner space' => ['1 000'],
        ];
    }

    #[DataProvider('invalidStrings')]
    public function test_invalid_strings_are_rejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        Quantity::normalize($value);
    }

    /**
     * @return array<string, array{float}>
     */
    public static function nonFiniteFloats(): array
    {
        return [
            'nan' => [NAN],
            'positive infinity' => [INF],
            'negative infinity' => [-INF],
        ];
    }

    #[DataProvider('nonFiniteFloats')]
    public function test_non_finite_floats_are_rejected(float $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        Quantity::normalize($value);
    }
}
