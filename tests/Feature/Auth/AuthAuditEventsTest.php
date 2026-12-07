<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Auth\AuthAuditLogger;
use App\Services\Auth\PasswordResetService;
use App\Services\Auth\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P9-02: credential/admin events must be durable in audit_events, never leak a
 * secret into the database or file log, and degrade to the log fallback when
 * the audit table is unavailable.
 */
class AuthAuditEventsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::Cashier): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_successful_password_login_writes_a_durable_audit_row(): void
    {
        $cashier = $this->staff();

        $this->post(route('kasir.login.attempt'), [
            'email' => $cashier->email,
            'password' => 'password',
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertDatabaseHas('audit_events', [
            'event' => 'auth.login_succeeded',
            'actor_id' => $cashier->id,
            'subject_type' => User::class,
            'subject_id' => $cashier->id,
        ]);
    }

    public function test_failed_login_writes_audit_row_without_the_submitted_password(): void
    {
        $cashier = $this->staff();

        $this->post(route('kasir.login.attempt'), [
            'email' => $cashier->email,
            'password' => 'wrong-password-must-not-leak',
        ])->assertSessionHasErrors('email');

        $context = (string) DB::table('audit_events')
            ->where('event', 'auth.login_failed')
            ->value('context');

        $this->assertStringContainsString('invalid_credentials', $context);
        $this->assertStringNotContainsString('wrong-password-must-not-leak', $context);
    }

    public function test_rate_limited_login_writes_a_blocked_audit_row(): void
    {
        $cashier = $this->staff();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('kasir.login.attempt'), [
                'email' => $cashier->email,
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post(route('kasir.login.attempt'), [
            'email' => $cashier->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseHas('audit_events', [
            'event' => 'auth.login_blocked',
            'subject_id' => null,
        ]);
        $this->assertSame('rate_limited', json_decode(
            (string) DB::table('audit_events')->where('event', 'auth.login_blocked')->value('context'),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['reason']);
    }

    public function test_password_reset_recovery_and_admin_reset_events_are_persisted(): void
    {
        Notification::fake();

        $admin = $this->staff(UserRole::Admin);
        $cashier = $this->staff();

        $this->post(route('kasir.forgot.send'), ['email' => $cashier->email]);

        $code = app(RecoveryCodeService::class)->generate($cashier, $admin)[0];
        $this->assertTrue(app(RecoveryCodeService::class)->redeem($cashier, $code));

        app(PasswordResetService::class)->resetToTemporaryPassword($cashier, $admin);

        $this->assertDatabaseHas('audit_events', ['event' => 'password.reset_link_sent', 'subject_id' => $cashier->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'recovery_codes.generated', 'subject_id' => $cashier->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'recovery_codes.redeemed', 'subject_id' => $cashier->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'admin.password_reset', 'subject_id' => $cashier->id]);
    }

    public function test_recovery_codes_are_redacted_from_both_audit_sinks(): void
    {
        Log::spy();

        $cashier = $this->staff();
        $rawCode = 'ABCD-EFGH-IJKL';

        app(AuthAuditLogger::class)->record('recovery_codes.redeemed', [
            'user_id' => $cashier->id,
            'recovery_code' => $rawCode,
            'nested' => ['code' => $rawCode],
        ]);

        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context): bool => $message === 'auth.recovery_codes.redeemed'
                && ! str_contains((string) json_encode($context), $rawCode),
        );

        $context = (string) DB::table('audit_events')
            ->where('event', 'recovery_codes.redeemed')
            ->value('context');

        $this->assertStringNotContainsString($rawCode, $context);
        $this->assertStringContainsString('[redacted]', $context);
    }

    public function test_role_and_status_change_events_are_persisted_by_the_audit_contract(): void
    {
        $actor = $this->staff(UserRole::Admin);
        $target = $this->staff(UserRole::Cashier);
        $audit = app(AuthAuditLogger::class);

        $audit->recordUserRoleChanged($actor, $target, UserRole::Cashier, UserRole::Admin);
        $audit->recordUserStatusChanged($actor, $target, UserStatus::Active, UserStatus::Inactive);

        $this->assertDatabaseHas('audit_events', [
            'event' => 'admin.user_role_changed',
            'actor_id' => $actor->id,
            'subject_id' => $target->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'admin.user_status_changed',
            'actor_id' => $actor->id,
            'subject_id' => $target->id,
        ]);
    }

    public function test_admin_reset_does_not_persist_the_temporary_password(): void
    {
        $admin = $this->staff(UserRole::Admin);
        $cashier = $this->staff();

        $temporaryPassword = app(PasswordResetService::class)
            ->resetToTemporaryPassword($cashier, $admin);

        $context = (string) DB::table('audit_events')
            ->where('event', 'admin.password_reset')
            ->value('context');

        $this->assertStringNotContainsString($temporaryPassword, $context);
    }

    public function test_missing_audit_table_falls_back_to_an_alertable_log_entry(): void
    {
        Schema::drop('audit_events');
        Log::spy();

        app(AuthAuditLogger::class)->record('auth.login_succeeded', [
            'user_id' => 123,
            'actor_id' => 123,
        ]);

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => $message === 'auth.audit.table_missing',
        );
    }
}
