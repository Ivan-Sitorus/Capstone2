<?php

namespace Tests\Unit\Support;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PDO;
use Tests\TestCase;

class BusinessTimeTest extends TestCase
{
    public function test_storage_is_utc_and_default_display_is_jakarta(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', config('app.display_timezone'));
        $this->assertSame('UTC', BusinessTime::storageTimezone());
        $this->assertSame('Asia/Jakarta', BusinessTime::displayTimezone());
    }

    public function test_2330_jakarta_belongs_to_the_correct_utc_instant_and_display_day(): void
    {
        $storage = BusinessTime::fromDisplay('2026-12-07 23:30:00');

        $this->assertSame('UTC', $storage->getTimezone()->getName());
        $this->assertSame('2026-12-07 16:30:00', $storage->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07', $storage->format('Y-m-d'));
        $this->assertSame('2026-12', $storage->format('Y-m'));

        $display = BusinessTime::toDisplay('2026-12-07 16:30:00');

        $this->assertSame('Asia/Jakarta', $display->getTimezone()->getName());
        $this->assertSame('2026-12-07 23:30:00', $display->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07', BusinessTime::displayDate('2026-12-07 16:30:00'));
        $this->assertSame($storage->getTimestamp(), $display->getTimestamp());
    }

    public function test_day_range_is_computed_in_business_timezone_and_returned_as_utc_half_open_bounds(): void
    {
        [$start, $end] = BusinessTime::dayRangeForDate('2026-12-07');

        $this->assertSame('UTC', $start->getTimezone()->getName());
        $this->assertSame('UTC', $end->getTimezone()->getName());
        $this->assertSame('2026-12-06 17:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 17:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame(24 * 60 * 60, $end->getTimestamp() - $start->getTimestamp());

        $lateAtNight = CarbonImmutable::parse('2026-12-07 23:30:00', 'Asia/Jakarta');

        $this->assertTrue($lateAtNight->greaterThanOrEqualTo($start));
        $this->assertTrue($lateAtNight->lessThan($end));

        $dayStart = BusinessTime::dayStart($lateAtNight);
        $dayEnd = BusinessTime::dayEnd($lateAtNight);

        $this->assertSame('Asia/Jakarta', $dayStart->getTimezone()->getName());
        $this->assertSame('2026-12-07 00:00:00', $dayStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 23:59:59', $dayEnd->format('Y-m-d H:i:s'));

        [$fromInstantStart, $fromInstantEnd] = BusinessTime::dayRange($lateAtNight);

        $this->assertSame($start->getTimestamp(), $fromInstantStart->getTimestamp());
        $this->assertSame($end->getTimestamp(), $fromInstantEnd->getTimestamp());
    }

    public function test_month_boundary_keeps_late_jakarta_time_in_the_correct_month(): void
    {
        [$decemberStart, $decemberEnd] = BusinessTime::monthRangeForMonth('2026-12');

        $this->assertSame('2026-11-30 17:00:00', $decemberStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 17:00:00', $decemberEnd->format('Y-m-d H:i:s'));

        $lateDecember = CarbonImmutable::parse('2026-12-31 23:30:00', 'Asia/Jakarta');

        $this->assertSame('2026-12-31', BusinessTime::displayDate($lateDecember));
        $this->assertSame('2026-12-31 16:30:00', $lateDecember->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($lateDecember->greaterThanOrEqualTo($decemberStart));
        $this->assertTrue($lateDecember->lessThan($decemberEnd));

        $monthStart = BusinessTime::monthStart($lateDecember);
        $monthEnd = BusinessTime::monthEnd($lateDecember);

        $this->assertSame('Asia/Jakarta', $monthStart->getTimezone()->getName());
        $this->assertSame('2026-12-01 00:00:00', $monthStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 23:59:59', $monthEnd->format('Y-m-d H:i:s'));

        $earlyJanuary = CarbonImmutable::parse('2027-01-01 00:30:00', 'Asia/Jakarta');

        $this->assertSame('2027-01-01', BusinessTime::displayDate($earlyJanuary));
        $this->assertSame('2026-12-31 17:30:00', $earlyJanuary->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($earlyJanuary->greaterThanOrEqualTo($decemberEnd));

        [$januaryStart, $januaryEnd] = BusinessTime::monthRangeForMonth('2027-01');

        $this->assertSame($decemberEnd->getTimestamp(), $januaryStart->getTimestamp());
        $this->assertTrue($earlyJanuary->greaterThanOrEqualTo($januaryStart));
        $this->assertTrue($earlyJanuary->lessThan($januaryEnd));
    }

    public function test_jakarta_offset_is_constant_because_it_has_no_dst(): void
    {
        foreach (['2026-01-15 05:00:00', '2026-07-15 05:00:00'] as $utc) {
            $display = BusinessTime::toDisplay($utc);

            $this->assertSame('+07:00', $display->format('P'));
            $this->assertSame(7 * 60 * 60, $display->getOffset());
        }

        $this->assertSame(7 * 60 * 60, CarbonImmutable::parse('2026-01-01 00:00:00', 'Asia/Jakarta')->getOffset());
        $this->assertSame(7 * 60 * 60, CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Jakarta')->getOffset());
        $this->assertStringContainsString("'+07:00'", BusinessTime::localDate('created_at'));
    }

    public function test_storage_and_display_represent_the_same_instant(): void
    {
        $display = BusinessTime::toDisplay('2026-12-07 16:30:00');
        $roundTrip = BusinessTime::fromDisplay($display);

        $this->assertSame('UTC', $roundTrip->getTimezone()->getName());
        $this->assertSame('2026-12-07 16:30:00', $roundTrip->format('Y-m-d H:i:s'));
        $this->assertSame($display->getTimestamp(), $roundTrip->getTimestamp());

        $now = BusinessTime::now();
        $nowDisplay = BusinessTime::nowDisplay();

        $this->assertSame('UTC', $now->getTimezone()->getName());
        $this->assertSame('Asia/Jakarta', $nowDisplay->getTimezone()->getName());
        $this->assertLessThanOrEqual(2, abs($nowDisplay->getTimestamp() - $now->getTimestamp()));
    }

    public function test_invalid_timezone_fails_clearly(): void
    {
        foreach (['Mars/Olympus', 'Asia/Nowhere'] as $timezone) {
            try {
                BusinessTime::displayTimezone($timezone);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($timezone, $exception->getMessage());
                $this->assertStringContainsString('tidak valid', $exception->getMessage());

                continue;
            }

            $this->fail("Timezone tidak valid [{$timezone}] tidak ditolak.");
        }

        try {
            BusinessTime::displayTimezone('');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('kosong', $exception->getMessage());
        }

        config(['app.display_timezone' => 'Invalid/Configured']);

        try {
            BusinessTime::nowDisplay();
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Invalid/Configured', $exception->getMessage());

            return;
        }

        $this->fail('Timezone tidak valid dari config tidak ditolak.');
    }

    public function test_sql_local_date_and_month_group_utc_storage_by_jakarta_calendar(): void
    {
        $this->assertSame("DATE(created_at, '+07:00')", BusinessTime::localDate('created_at'));
        $this->assertSame("strftime('%Y-%m', created_at, '+07:00')", BusinessTime::localMonth('created_at'));

        $pdo = new PDO('sqlite::memory:');
        $date = $pdo->prepare('SELECT '.BusinessTime::localDate('?'));
        $month = $pdo->prepare('SELECT '.BusinessTime::localMonth('?'));

        $cases = [
            ['2026-12-07 16:30:00', '2026-12-07', '2026-12'],
            ['2026-12-07 17:30:00', '2026-12-08', '2026-12'],
            ['2026-12-31 16:30:00', '2026-12-31', '2026-12'],
            ['2026-12-31 17:30:00', '2027-01-01', '2027-01'],
        ];

        foreach ($cases as [$utc, $expectedDate, $expectedMonth]) {
            $date->execute([$utc]);
            $month->execute([$utc]);

            $this->assertSame($expectedDate, $date->fetchColumn(), "Tanggal bisnis salah untuk {$utc}");
            $this->assertSame($expectedMonth, $month->fetchColumn(), "Bulan bisnis salah untuk {$utc}");
        }
    }

    public function test_invalid_display_dates_and_months_are_rejected(): void
    {
        foreach (['2026-02-30', '07-12-2026', '2026-2-7'] as $date) {
            try {
                BusinessTime::dayRangeForDate($date);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($date, $exception->getMessage());

                continue;
            }

            $this->fail("Tanggal tidak valid [{$date}] tidak ditolak.");
        }

        try {
            BusinessTime::monthRangeForMonth('2026-13');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('2026-13', $exception->getMessage());

            return;
        }

        $this->fail('Bulan tidak valid [2026-13] tidak ditolak.');
    }
}
