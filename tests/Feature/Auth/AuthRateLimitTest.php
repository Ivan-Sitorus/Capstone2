<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Auth\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P9-02: one failure budget covers password, account-status, and role probes;
 * recovery attempts remain throttled at the route boundary.
 */
class AuthRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::Cashier, UserStatus $status = UserStatus::Active): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => $status->value,
        ]);
    }

    public function test_failed_password_attempts_are_limited_and_return_retry_after(): void
    {
        $cashier = $this->staff();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $cashier->email,
                'password' => 'wrong-password',
            ])->assertRedirect(route('kasir.login'))
                ->assertSessionHasErrors('email');
        }

        $response = $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => $cashier->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('kasir.login'))
            ->assertSessionHasErrors('email')
            ->assertHeader('Retry-After');

        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) session('errors')->first('email'),
        );

        $this->assertGuest('web');
    }

    public function test_role_rejections_consume_the_same_failure_budget(): void
    {
        $admin = $this->staff(UserRole::Admin);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $admin->email,
                'password' => 'password',
            ])->assertRedirect(route('kasir.login'))
                ->assertSessionHasErrors(['email' => 'Akun ini tidak memiliki akses ke Kasir.']);
        }

        $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) session('errors')->first('email'),
        );
        $this->assertGuest('web');
        $this->assertGuest('admin');
    }

    public function test_inactive_account_rejections_consume_the_same_failure_budget(): void
    {
        $cashier = $this->staff(status: UserStatus::Inactive);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $cashier->email,
                'password' => 'password',
            ])->assertSessionHasErrors(['email' => 'Akun ini dinonaktifkan. Hubungi admin.']);
        }

        $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => $cashier->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) session('errors')->first('email'),
        );
    }

    public function test_recovery_login_attempts_are_rate_limited(): void
    {
        $cashier = $this->staff();
        app(RecoveryCodeService::class)->generate($cashier);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('kasir.login.recovery.attempt'), [
                'email' => $cashier->email,
                'recovery_code' => 'AAAA-BBBB-CCCC',
            ])->assertRedirect();
        }

        $this->post(route('kasir.login.recovery.attempt'), [
            'email' => $cashier->email,
            'recovery_code' => 'AAAA-BBBB-CCCC',
        ])->assertStatus(429);

        $this->assertGuest('web');
    }
}
