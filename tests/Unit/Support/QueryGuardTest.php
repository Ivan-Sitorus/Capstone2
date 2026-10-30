<?php

namespace Tests\Unit\Support;

use App\Exceptions\QueryTooLargeException;
use App\Support\QueryGuard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QueryGuardTest extends TestCase
{
    public function test_date_range_exactly_at_max_days_passes(): void
    {
        QueryGuard::assertDateRange('2026-01-01', '2026-01-30', 30);

        $this->addToAssertionCount(1);
    }

    public function test_date_range_one_day_over_max_fails(): void
    {
        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Rentang tanggal maksimal 30 hari');

        QueryGuard::assertDateRange('2026-01-01', '2026-01-31', 30);
    }

    public function test_single_day_range_counts_as_one_day(): void
    {
        QueryGuard::assertDateRange('2026-05-10', '2026-05-10', 1);

        $this->addToAssertionCount(1);
    }

    public function test_reversed_range_is_rejected(): void
    {
        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('tanggal awal melewati tanggal akhir');

        QueryGuard::assertDateRange('2026-02-01', '2026-01-01', 30);
    }

    public function test_missing_bounds_skip_validation(): void
    {
        QueryGuard::assertDateRange(null, '2026-01-31', 1);
        QueryGuard::assertDateRange('2026-01-01', null, 1);
        QueryGuard::assertDateRange(null, null, 1);
        QueryGuard::assertDateRange('', '2026-01-31', 1);

        $this->addToAssertionCount(1);
    }

    public function test_invalid_date_format_maps_to_422(): void
    {
        try {
            QueryGuard::assertDateRange('bukan-tanggal', '2026-01-31', 30);
            $this->fail('Expected QueryTooLargeException.');
        } catch (QueryTooLargeException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('Format tanggal tidak valid', $e->getMessage());
        }
    }

    public function test_row_count_exactly_at_max_passes(): void
    {
        QueryGuard::assertRowCount(5000, 5000);

        $this->addToAssertionCount(1);
    }

    public function test_row_count_over_max_fails_with_422(): void
    {
        try {
            QueryGuard::assertRowCount(5001, 5000);
            $this->fail('Expected QueryTooLargeException.');
        } catch (QueryTooLargeException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('melebihi batas 5000', $e->getMessage());
        }
    }

    public function test_duration_exactly_at_max_passes(): void
    {
        QueryGuard::assertDuration(5.0, 5.0);

        $this->addToAssertionCount(1);
    }

    public function test_duration_over_max_fails_with_409(): void
    {
        try {
            QueryGuard::assertDuration(5.01, 5.0);
            $this->fail('Expected QueryTooLargeException.');
        } catch (QueryTooLargeException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertStringContainsString('terlalu lama', $e->getMessage());
        }
    }

    public function test_invalid_limits_are_programming_errors(): void
    {
        $this->expectException(InvalidArgumentException::class);

        QueryGuard::assertDateRange('2026-01-01', '2026-01-02', 0);
    }
}
