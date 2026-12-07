<?php

namespace Tests\Feature\Profile;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Kontrak P3-12: enam command retensi/verifikasi terjadwal tepat sekali,
 * memakai satu zona waktu, `withoutOverlapping`, dan cron expression valid.
 *
 * P5-05 tetap menjadi verifikasi final `schedule:list` di VPS; test ini
 * mengunci kontrak di level aplikasi.
 */
class SchedulerScheduleTest extends TestCase
{
    private const TIMEZONE = 'Asia/Jakarta';

    /**
     * @var array<string, array{description: string, expression: string, expires_at: int}>
     */
    private const EXPECTED = [
        'exports:cleanup' => [
            'description' => 'cleanup-expired-exports',
            'expression' => '0 1 * * *',
            'expires_at' => 60,
        ],
        'stock:release-expired-reservations' => [
            'description' => 'release-expired-stock-reservations',
            'expression' => '* * * * *',
            'expires_at' => 5,
        ],
        'datamining:prune' => [
            'description' => 'prune-datamining-runs',
            'expression' => '30 1 * * *',
            'expires_at' => 120,
        ],
        'ops:prune' => [
            'description' => 'prune-operational-data',
            'expression' => '0 2 * * *',
            'expires_at' => 120,
        ],
        'qris:prune' => [
            'description' => 'prune-qris-proofs',
            'expression' => '30 2 * * *',
            'expires_at' => 120,
        ],
        'backup:verify' => [
            'description' => 'verify-database-backup',
            'expression' => '0 3 * * *',
            'expires_at' => 180,
        ],
    ];

    public function test_schedule_list_contains_all_six_commands_exactly_once(): void
    {
        $entries = $this->scheduleList();

        $commands = array_map(
            fn (array $entry): string => $this->commandName((string) $entry['command']),
            $entries,
        );

        sort($commands);

        $expected = array_keys(self::EXPECTED);
        sort($expected);

        $this->assertSame($expected, $commands, 'schedule:list harus memuat enam command P3-12 tepat sekali.');
        $this->assertCount(6, array_unique($commands), 'Tidak boleh ada command terjadwal yang duplikat.');

        $descriptions = array_map(
            static fn (array $entry): string => (string) $entry['description'],
            $entries,
        );

        $this->assertCount(6, array_unique($descriptions), 'Nama/deskripsi jadwal harus unik.');

        foreach (self::EXPECTED as $command => $expectedEntry) {
            $this->assertContains(
                $expectedEntry['description'],
                $descriptions,
                "Deskripsi jadwal [{$command}] tidak ditemukan di schedule:list.",
            );
        }
    }

    public function test_each_scheduled_command_is_registered_in_artisan(): void
    {
        $registered = array_keys(Artisan::all());

        foreach (array_keys(self::EXPECTED) as $command) {
            $this->assertContains($command, $registered, "Command [{$command}] tidak terdaftar di Artisan.");
        }
    }

    public function test_schedule_events_share_timezone_use_non_overlapping_and_valid_cron(): void
    {
        $events = $this->scheduleEvents();

        $this->assertCount(6, $events, 'Harus ada tepat enam event jadwal P3-12.');
        $this->assertCount(6, array_unique(array_map(
            static fn (Event $event): string => $event->description,
            $events,
        )), 'Nama event jadwal harus unik.');

        $this->assertCount(6, array_unique(array_map(
            static fn (Event $event): string => $event->mutexName(),
            $events,
        )), 'Mutex tiap event harus unik agar tanpa tumpang tindih tidak saling mengunci.');

        foreach ($events as $event) {
            $command = $this->commandName((string) $event->command);
            $expected = self::EXPECTED[$command] ?? null;

            $this->assertNotNull($expected, "Event tak terduga terjadwal: [{$command}].");

            $this->assertSame(
                self::TIMEZONE,
                $event->timezone,
                "Zona waktu [{$command}] harus konsisten ".self::TIMEZONE.'.',
            );
            $this->assertTrue(
                $event->withoutOverlapping,
                "Command [{$command}] harus memakai withoutOverlapping.",
            );
            $this->assertSame(
                $expected['expires_at'],
                $event->expiresAt,
                "Masa kunci [{$command}] tidak sesuai.",
            );
            $this->assertGreaterThan(0, $event->expiresAt, "Masa kunci [{$command}] harus positif.");
            $this->assertLessThan(1440, $event->expiresAt, "Masa kunci [{$command}] harus di bawah 24 jam.");

            $this->assertTrue(
                CronExpression::isValidExpression($event->expression),
                "Cron expression [{$command}] tidak valid: {$event->expression}.",
            );
            $this->assertSame(
                $expected['expression'],
                $event->expression,
                "Cron expression [{$command}] tidak sesuai jadwal yang disepakati.",
            );
        }
    }

    public function test_scheduler_never_schedules_itself(): void
    {
        foreach ($this->scheduleEvents() as $event) {
            $command = $this->commandName((string) $event->command);

            $this->assertStringNotContainsString(
                'schedule:run',
                $command,
                'Scheduler tidak boleh menjadwalkan schedule:run.',
            );
            $this->assertStringNotContainsString(
                'schedule:work',
                $command,
                'Scheduler tidak boleh menjadwalkan schedule:work.',
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scheduleList(): array
    {
        $exitCode = Artisan::call('schedule:list', ['--json' => true]);
        $output = trim(Artisan::output());

        $this->assertSame(0, $exitCode, 'schedule:list gagal: '.$output);
        $this->assertNotSame('', $output, 'schedule:list tidak menghasilkan output.');

        $entries = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($entries);
        $this->assertTrue(array_is_list($entries));

        return $entries;
    }

    /**
     * @return list<Event>
     */
    private function scheduleEvents(): array
    {
        // schedule:list memastikan kernel konsol dan routes/console.php dimuat.
        $this->scheduleList();

        return array_values(app(Schedule::class)->events());
    }

    private function commandName(string $command): string
    {
        $command = Event::normalizeCommand($command);
        $prefix = 'php artisan ';

        $this->assertStringStartsWith($prefix, $command, "Command jadwal tidak dikenali: [{$command}].");

        return substr($command, strlen($prefix));
    }
}
