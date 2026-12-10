<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * H7: route throttles must key on identity, not on the client IP.
 *
 * On Vercel with TRUSTED_PROXIES empty every request appears to come from the
 * ingress proxy. These tests use different REMOTE_ADDR / X-Forwarded-For values
 * to prove the buckets follow the email, user, or customer identity instead.
 */
class IdentityRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_login_limit_is_per_email_from_the_same_ip(): void
    {
        $blocked = $this->cashier();
        $other = $this->cashier();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $blocked->email,
                'password' => 'wrong-password',
            ])->assertRedirect(route('kasir.login'))
                ->assertSessionHasErrors('email');
        }

        $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
            'email' => $blocked->email,
            'password' => 'password',
        ])->assertRedirect(route('kasir.login'))
            ->assertSessionHasErrors('email')
            ->assertHeader('Retry-After');

        // Same IP, different identity: the other cashier is not locked out.
        $this->post(route('kasir.login.attempt'), [
            'email' => $other->email,
            'password' => 'password',
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertAuthenticatedAs($other);
    }

    public function test_same_email_shares_one_bucket_when_forwarded_for_changes(): void
    {
        $cashier = $this->cashier();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.login'))->post(route('kasir.login.attempt'), [
                'email' => $cashier->email,
                'password' => 'wrong-password',
            ])->assertRedirect(route('kasir.login'));
        }

        // A different peer address and a spoofed forwarding header must not
        // open a fresh budget for the same account.
        $this->from(route('kasir.login'))
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->withHeader('X-Forwarded-For', '198.51.100.23')
            ->post(route('kasir.login.attempt'), [
                'email' => $cashier->email,
                'password' => 'password',
            ])->assertRedirect(route('kasir.login'))
            ->assertSessionHasErrors('email')
            ->assertHeader('Retry-After');

        $this->assertGuest('web');
    }

    public function test_password_recovery_limit_is_per_email(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('kasir.forgot'))->post(route('kasir.forgot.send'), [
                'email' => 'first@example.test',
            ])->assertRedirect(route('kasir.forgot'));
        }

        $this->from(route('kasir.forgot'))->post(route('kasir.forgot.send'), [
            'email' => 'first@example.test',
        ])->assertStatus(429);

        // Same IP, different email: recovery for the second account still works.
        $this->from(route('kasir.forgot'))->post(route('kasir.forgot.send'), [
            'email' => 'second@example.test',
        ])->assertRedirect(route('kasir.forgot'));
    }

    public function test_route_without_identity_uses_a_constant_fallback_key(): void
    {
        Route::middleware('throttle:password-recovery')
            ->post('/__rate-limit/no-identity', fn () => response('ok'));

        // Rotate the peer address on every hit: a missing identity must still
        // accumulate in one constant bucket instead of disabling the limiter.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($attempt + 1)])
                ->post('/__rate-limit/no-identity')
                ->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->post('/__rate-limit/no-identity')
            ->assertStatus(429);
    }
}
