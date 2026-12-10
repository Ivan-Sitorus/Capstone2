<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Providers\Filament\IdentityLogin;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * H7 for the admin panel: Filament's default Livewire limiter is keyed by IP,
 * which is the shared ingress proxy on Vercel. The custom login page keys the
 * same 5/minute budget by normalised email + the admin guard.
 */
class AdminLoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_admin_login_limit_is_per_email(): void
    {
        $blocked = $this->admin('blocked-admin@example.test');
        $other = $this->admin('other-admin@example.test');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            Livewire::test(IdentityLogin::class)
                ->set('data.email', $blocked->email)
                ->set('data.password', 'wrong-password')
                ->call('authenticate');
        }

        Livewire::test(IdentityLogin::class)
            ->set('data.email', $blocked->email)
            ->set('data.password', 'password')
            ->call('authenticate');

        $this->assertGuest('admin');

        Livewire::test(IdentityLogin::class)
            ->set('data.email', $other->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($other, 'admin');
    }
}
