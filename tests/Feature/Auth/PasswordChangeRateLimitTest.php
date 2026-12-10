<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H7: the password-change limiter is keyed by user id, so one account using
 * up its 10/minute budget does not throttle another account behind the same
 * proxy IP.
 */
class PasswordChangeRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_limit_is_per_authenticated_user(): void
    {
        $first = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
        ]);
        $second = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
        ]);

        $this->actingAs($first);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->from(route('password.change'))->post(route('password.change.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])->assertRedirect(route('password.change'))
                ->assertSessionHasErrors('current_password');
        }

        $this->post(route('password.change.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(429)->assertHeader('Retry-After');

        // Same IP, different user id: independent bucket.
        $this->actingAs($second);

        $this->from(route('password.change'))->post(route('password.change.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('password.change'))
            ->assertSessionHasErrors('current_password');
    }
}
