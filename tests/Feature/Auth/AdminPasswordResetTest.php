<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::Cashier, array $attributes = []): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => UserStatus::Active->value,
            ...$attributes,
        ]);
    }

    private function asAdmin(User $admin): void
    {
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    public function test_filament_password_reset_pages_are_registered(): void
    {
        $this->assertSame(
            RequestPasswordReset::class,
            Filament::getPanel('admin')->getRequestPasswordResetRouteAction(),
        );

        $this->get(route('filament.admin.auth.password-reset.request'))->assertOk();
    }

    public function test_admin_reset_action_sets_temporary_password_and_invalidates_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->staff(UserRole::Admin);
        $target = $this->staff();
        $this->asAdmin($admin);

        $sessionId = (string) Str::uuid();
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $target->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('reset_password')->table($target));

        $target->refresh();
        $this->assertTrue($target->must_change_password);
        $this->assertFalse(Hash::check('password', $target->password));
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
    }

    public function test_must_change_password_blocks_cashier_until_password_is_changed(): void
    {
        $cashier = $this->staff(UserRole::Cashier, ['must_change_password' => true]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.order.create'))
            ->assertRedirect(route('password.change'));

        $this->post(route('password.change.update'), [
            'current_password' => 'password',
            'password' => 'fresh-password-123',
            'password_confirmation' => 'fresh-password-123',
        ])->assertRedirect(route('kasir.dashboard'));

        $cashier->refresh();
        $this->assertFalse($cashier->must_change_password);
        $this->assertTrue(Hash::check('fresh-password-123', $cashier->password));

    }

    public function test_must_change_password_blocks_admin_panel(): void
    {
        $admin = $this->staff(UserRole::Admin, ['must_change_password' => true]);

        $this->actingAs($admin, 'admin')
            ->get('/admin')
            ->assertRedirect(route('password.change'));
    }

    public function test_admin_recover_command_resets_admin_and_forces_change(): void
    {
        $admin = $this->staff(UserRole::Admin);

        $this->artisan('admin:recover', ['email' => $admin->email])
            ->assertSuccessful()
            ->expectsOutputToContain('Kata sandi sementara');

        $admin->refresh();
        $this->assertTrue($admin->must_change_password);
        $this->assertFalse(Hash::check('password', $admin->password));
    }

    public function test_admin_recover_command_refuses_non_local_environment(): void
    {
        $admin = $this->staff(UserRole::Admin);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan('admin:recover', ['email' => $admin->email])
            ->assertFailed()
            ->expectsOutputToContain('hanya boleh dijalankan');

        $admin->refresh();
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check('password', $admin->password));
    }
}
