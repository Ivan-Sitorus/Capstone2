<?php

namespace Tests\Feature\Profile;

use App\Models\CashierHistory;
use App\Models\User;
use App\Services\CashierHistoryService;
use App\Support\TerminalIdentity;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class TerminalSingleWriterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'profiles.active' => 'vps',
            'profiles.terminal.code' => null,
            'profiles.terminal.lock_key' => 'terminal.active_writer',
            'profiles.terminal.lock_ttl_seconds' => 900,
            'profiles.terminal.heartbeat_seconds' => 30,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_second_terminal_is_rejected_with_409_and_first_continues(): void
    {
        $first = TerminalIdentity::claim('session-first');

        $this->assertSame('VPS-01', $first['terminal_code']);
        $this->assertSame(1, DB::table('app_settings')
            ->where('key', 'terminal.active_writer')
            ->count());

        config(['profiles.terminal.code' => 'T02']);

        try {
            TerminalIdentity::claim('session-second');
            $this->fail('Expected the second terminal to be rejected.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString('VPS-01', $exception->getMessage());
            $this->assertStringContainsString('T02', $exception->getMessage());
            $this->assertStringContainsString('app_settings', $exception->getMessage());
            $this->assertStringContainsString('kedaluwarsa', $exception->getMessage());
        }

        config(['profiles.terminal.code' => null]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:02:00'));

        $heartbeat = TerminalIdentity::heartbeat('session-first');

        $this->assertSame('VPS-01', $heartbeat['terminal_code']);
        $this->assertSame('2026-12-07T10:02:00+00:00', $heartbeat['last_seen_at']);

        $stored = DB::table('app_settings')->where('key', 'terminal.active_writer')->value('value');
        $decoded = json_decode((string) $stored, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('VPS-01', $decoded['terminal_code']);
        $this->assertSame('2026-12-07T10:02:00+00:00', $decoded['last_seen_at']);
        $this->assertSame(1, DB::table('app_settings')
            ->where('key', 'terminal.active_writer')
            ->count());
    }

    public function test_second_cashier_terminal_is_rejected_while_first_session_continues(): void
    {
        config(['profiles.terminal.code' => 'T01']);

        $firstUser = User::factory()->create(['role' => 'cashier']);
        $secondUser = User::factory()->create(['role' => 'cashier']);
        $service = new CashierHistoryService;

        $firstSession = $service->startSession($firstUser);

        $this->assertInstanceOf(CashierHistory::class, $firstSession);
        $this->assertTrue($firstSession->is_active);

        $auditContext = DB::table('audit_events')
            ->where('event', 'cashier.session.started')
            ->value('context');
        $decoded = json_decode((string) $auditContext, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('T01', $decoded['terminal_code']);
        $this->assertNull($decoded['device_id']);
        $this->assertSame('vps', $decoded['profile']);

        config(['profiles.terminal.code' => 'T02']);

        try {
            $service->startSession($secondUser);
            $this->fail('Expected the second cashier terminal to be rejected.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString('T01', $exception->getMessage());
            $this->assertStringContainsString('T02', $exception->getMessage());
        }

        $this->assertFalse(CashierHistory::where('user_id', $secondUser->id)->exists());
        $this->assertTrue($firstSession->fresh()->is_active);

        config(['profiles.terminal.code' => 'T01']);
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:02:00'));

        $service->updateActivity($firstSession);

        $this->assertSame(
            now()->timestamp,
            $firstSession->fresh()->last_activity_at->timestamp,
            'The first terminal must keep updating its cashier session.',
        );
    }

    public function test_first_terminal_releases_lock_after_its_last_session_ends(): void
    {
        config(['profiles.terminal.code' => 'T01']);

        $firstUser = User::factory()->create(['role' => 'cashier']);
        $secondUser = User::factory()->create(['role' => 'cashier']);
        $service = new CashierHistoryService;

        $firstSession = $service->startSession($firstUser);

        $this->assertInstanceOf(CashierHistory::class, $firstSession);
        $this->assertTrue(DB::table('app_settings')->where('key', 'terminal.active_writer')->exists());

        $service->endSession($firstSession);

        $this->assertFalse(DB::table('app_settings')->where('key', 'terminal.active_writer')->exists());

        config(['profiles.terminal.code' => 'T02']);

        $secondSession = $service->startSession($secondUser);

        $this->assertInstanceOf(CashierHistory::class, $secondSession);
        $this->assertTrue($secondSession->is_active);
        $this->assertSame('T02', TerminalIdentity::currentWriter()['terminal_code']);
    }

    public function test_stale_lock_can_be_taken_over_after_ttl(): void
    {
        config([
            'profiles.terminal.code' => 'T01',
            'profiles.terminal.lock_ttl_seconds' => 60,
        ]);

        TerminalIdentity::claim('session-first');

        config(['profiles.terminal.code' => 'T02']);
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:01:01'));

        $claimed = TerminalIdentity::claim('session-second');

        $this->assertSame('T02', $claimed['terminal_code']);
        $this->assertSame('T02', TerminalIdentity::currentWriter()['terminal_code']);
    }
}
