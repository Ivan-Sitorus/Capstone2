<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\PasswordRecoveryCode;
use App\Models\User;
use App\Services\Auth\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P9-02: recovery codes carry an expiry, expired rows are rejected, and
 * regeneration replaces the old set instead of leaving usable codes behind.
 */
class RecoveryCodeExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::Cashier): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_expires_at_column_is_added_by_an_additive_migration(): void
    {
        $this->assertTrue(Schema::hasColumn('password_recovery_codes', 'expires_at'));
    }

    public function test_generated_codes_receive_a_180_day_expiry(): void
    {
        $cashier = $this->staff();

        app(RecoveryCodeService::class)->generate($cashier);

        $codes = PasswordRecoveryCode::query()->where('user_id', $cashier->id)->get();

        $this->assertCount(8, $codes);
        $this->assertTrue($codes->every(fn (PasswordRecoveryCode $code): bool => $code->expires_at !== null));

        $expected = now()->addDays(RecoveryCodeService::EXPIRY_DAYS);

        $this->assertTrue(
            $codes->every(fn (PasswordRecoveryCode $code): bool => $code->expires_at->between(
                $expected->copy()->subMinute(),
                $expected->copy()->addMinute(),
            )),
        );
    }

    public function test_expired_code_is_rejected_and_does_not_mark_the_user_for_password_change(): void
    {
        $cashier = $this->staff();
        $service = app(RecoveryCodeService::class);
        $code = $service->generate($cashier)[0];

        PasswordRecoveryCode::query()
            ->where('user_id', $cashier->id)
            ->update(['expires_at' => now()->subSecond()]);

        $this->assertFalse($service->redeem($cashier, $code));
        $this->assertFalse($cashier->refresh()->must_change_password);
        $this->assertSame(0, PasswordRecoveryCode::query()
            ->where('user_id', $cashier->id)
            ->whereNotNull('used_at')
            ->count());
    }

    public function test_expired_code_cannot_be_used_through_the_recovery_login_page(): void
    {
        $cashier = $this->staff();
        $code = app(RecoveryCodeService::class)->generate($cashier)[0];

        DB::table('password_recovery_codes')
            ->where('user_id', $cashier->id)
            ->update(['expires_at' => now()->subMinute()]);

        $this->from(route('kasir.login.recovery'))
            ->post(route('kasir.login.recovery.attempt'), [
                'email' => $cashier->email,
                'recovery_code' => $code,
            ])
            ->assertRedirect(route('kasir.login.recovery'))
            ->assertSessionHasErrors('email');

        $this->assertGuest('web');
        $this->assertGuest('admin');
    }

    public function test_legacy_code_without_expiry_stays_redeemable_until_backfill(): void
    {
        $cashier = $this->staff();
        $service = app(RecoveryCodeService::class);
        $code = $service->generate($cashier)[0];

        DB::table('password_recovery_codes')
            ->where('user_id', $cashier->id)
            ->update(['expires_at' => null]);

        $this->assertTrue($service->redeem($cashier, $code));
    }

    public function test_regenerate_deletes_old_rows_and_issues_a_fresh_expiry_window(): void
    {
        $cashier = $this->staff();
        $service = app(RecoveryCodeService::class);

        $oldCode = $service->generate($cashier)[0];
        $oldIds = PasswordRecoveryCode::query()->where('user_id', $cashier->id)->pluck('id')->all();

        $newCode = $service->generate($cashier)[0];
        $newIds = PasswordRecoveryCode::query()->where('user_id', $cashier->id)->pluck('id')->all();

        $this->assertEmpty(array_intersect($oldIds, $newIds));
        $this->assertFalse($service->redeem($cashier, $oldCode));
        $this->assertTrue($service->redeem($cashier, $newCode));
    }

    public function test_recovery_redemption_invalidates_existing_sessions(): void
    {
        config(['session.driver' => 'database']);
        $cashier = $this->staff();
        $code = app(RecoveryCodeService::class)->generate($cashier)[0];

        $sessionId = (string) Str::uuid();
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $cashier->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);

        $this->post(route('kasir.login.recovery.attempt'), [
            'email' => $cashier->email,
            'recovery_code' => $code,
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
    }
}
