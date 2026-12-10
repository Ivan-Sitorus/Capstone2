<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Providers\Filament\IdentityRequestPasswordReset;
use App\Services\Auth\PasswordResetService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
            IdentityRequestPasswordReset::class,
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

    public function test_admin_cannot_reset_their_own_password_from_the_admin_action(): void
    {
        $admin = $this->staff(UserRole::Admin);

        try {
            app(PasswordResetService::class)->resetToTemporaryPassword($admin, $admin);
            $this->fail('Self reset should have been rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Tidak dapat mereset kata sandi akun sendiri dari panel admin. Gunakan halaman ubah kata sandi.',
                $exception->errors()['user'][0] ?? null,
            );
        }

        $admin->refresh();
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertFalse($admin->must_change_password);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'admin.password_reset_blocked',
            'actor_id' => $admin->id,
            'subject_id' => $admin->id,
        ]);
    }

    public function test_non_admin_actor_cannot_reset_a_password(): void
    {
        $cashier = $this->staff();
        $target = $this->staff();

        try {
            app(PasswordResetService::class)->resetToTemporaryPassword($target, $cashier);
            $this->fail('A cashier actor must not be able to reset staff passwords.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Hanya admin aktif yang dapat mereset kata sandi pengguna lain.',
                $exception->errors()['user'][0] ?? null,
            );
        }

        $target->refresh();
        $this->assertTrue(Hash::check('password', $target->password));
        $this->assertDatabaseHas('audit_events', [
            'event' => 'admin.password_reset_blocked',
            'actor_id' => $cashier->id,
            'subject_id' => $target->id,
        ]);
    }

    public function test_active_admin_cannot_reset_another_admin_from_the_panel(): void
    {
        $actor = $this->staff(UserRole::Admin);
        $target = $this->staff(UserRole::Admin);

        try {
            app(PasswordResetService::class)->resetToTemporaryPassword($target, $actor);
            $this->fail('An admin must not reset a peer admin from the panel.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Akun admin lain tidak dapat direset dari panel. Gunakan kode pemulihan admin atau admin:recover dari CLI.',
                $exception->errors()['user'][0] ?? null,
            );
        }

        $target->refresh();
        $this->assertTrue(Hash::check('password', $target->password));
        $this->assertFalse($target->must_change_password);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'admin.password_reset_blocked',
            'actor_id' => $actor->id,
            'subject_id' => $target->id,
        ]);
    }

    public function test_single_active_admin_still_has_a_console_recovery_path(): void
    {
        $admin = $this->staff(UserRole::Admin);

        $temporaryPassword = app(PasswordResetService::class)
            ->resetToTemporaryPassword($admin);

        $this->assertNotSame('', $temporaryPassword);
        $this->assertTrue($admin->refresh()->must_change_password);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'password.temporary_reset',
            'subject_id' => $admin->id,
        ]);
    }
}
