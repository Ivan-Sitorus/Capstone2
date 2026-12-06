<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\CashierPasswordReset;
use App\Services\Auth\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class UserCaseSensitivityTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role, string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'role' => $role->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_mixed_case_email_resolves_the_lowercase_admin_record_for_role_check(): void
    {
        $admin = $this->staff(UserRole::Admin, 'admin@example.com');

        $response = $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => 'Admin@Example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('kasir.login'))
            ->assertSessionHasErrors(['email' => 'Akun ini tidak memiliki akses ke Kasir.']);

        $this->assertGuest('web');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@example.com']);
    }

    public function test_login_with_mixed_case_email_authenticates_cashier(): void
    {
        $cashier = $this->staff(UserRole::Cashier, 'cashier@example.com');

        $response = $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => 'Cashier@Example.COM',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('kasir.order.create'))
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($cashier, 'web');
    }

    public function test_failed_login_attempts_are_rate_limited_across_email_case_variants(): void
    {
        $this->staff(UserRole::Cashier, 'cashier@example.com');

        $variants = [
            'Cashier@Example.com',
            'CASHIER@EXAMPLE.COM',
            'cashier@Example.com',
            'Cashier@example.COM',
            'CASHIER@example.com',
        ];

        foreach ($variants as $variant) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $variant,
                'password' => 'wrong-password',
            ])->assertRedirect(route('kasir.login'))
                ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah']);
        }

        $response = $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => 'cashier@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('kasir.login'))
            ->assertSessionHasErrors('email');

        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) session('errors')->first('email'),
        );
        $this->assertGuest('web');
    }

    public function test_password_reset_request_normalizes_mixed_case_email(): void
    {
        Notification::fake();
        $cashier = $this->staff(UserRole::Cashier, 'cashier@example.com');

        $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => 'Cashier@Example.COM'])
            ->assertRedirect(route('kasir.forgot'))
            ->assertSessionHas('status');

        Notification::assertSentTo($cashier, CashierPasswordReset::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'cashier@example.com']);
    }

    public function test_password_reset_form_normalizes_query_email(): void
    {
        $this->get(route('kasir.reset.form', [
            'token' => 'test-token',
            'email' => 'Cashier@Example.COM',
        ]))
            ->assertOk()
            ->assertSee('cashier@example.com', false);
    }

    public function test_password_reset_submission_accepts_mixed_case_email(): void
    {
        $cashier = $this->staff(UserRole::Cashier, 'cashier@example.com');
        $token = Password::broker()->createToken($cashier);

        $this->post(route('kasir.reset.submit'), [
            'token' => $token,
            'email' => 'Cashier@Example.COM',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('kasir.login'));

        $cashier->refresh();
        $this->assertTrue(Hash::check('new-password-123', $cashier->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $cashier->email]);
    }

    public function test_recovery_login_normalizes_mixed_case_email(): void
    {
        $cashier = $this->staff(UserRole::Cashier, 'cashier@example.com');
        $code = app(RecoveryCodeService::class)->generate($cashier)[0];

        $this->post(route('kasir.login.recovery.attempt'), [
            'email' => 'Cashier@Example.COM',
            'recovery_code' => $code,
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertAuthenticatedAs($cashier, 'web');
    }
}
