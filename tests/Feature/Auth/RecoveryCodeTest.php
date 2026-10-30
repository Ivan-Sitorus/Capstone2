<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\PasswordRecoveryCode;
use App\Models\User;
use App\Services\Auth\RecoveryCodeService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class RecoveryCodeTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::Cashier): User
    {
        return User::factory()->create([
            'role' => $role->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    public function test_generated_codes_are_stored_as_hashes_only(): void
    {
        $cashier = $this->staff();
        $codes = app(RecoveryCodeService::class)->generate($cashier);

        $this->assertCount(8, $codes);
        $this->assertSame(8, PasswordRecoveryCode::query()->where('user_id', $cashier->id)->count());

        $stored = PasswordRecoveryCode::query()->where('user_id', $cashier->id)->orderBy('id')->get();

        foreach ($codes as $index => $code) {
            $this->assertNotSame($code, $stored[$index]->code_hash);
            $this->assertTrue(Hash::check(app(RecoveryCodeService::class)->normalize($code), $stored[$index]->code_hash));
        }
    }

    public function test_regenerate_deletes_old_codes_and_old_code_no_longer_works(): void
    {
        $cashier = $this->staff();
        $service = app(RecoveryCodeService::class);

        $oldCodes = $service->generate($cashier);
        $newCodes = $service->generate($cashier);

        $this->assertFalse($service->redeem($cashier, $oldCodes[0]));
        $this->assertTrue($service->redeem($cashier, $newCodes[0]));
        $this->assertSame(8, PasswordRecoveryCode::query()->where('user_id', $cashier->id)->count());
    }

    public function test_recovery_code_can_only_be_redeemed_once_and_forces_password_change(): void
    {
        $cashier = $this->staff();
        $service = app(RecoveryCodeService::class);
        $code = $service->generate($cashier)[0];

        $this->assertTrue($service->redeem($cashier, $code));
        $this->assertFalse($service->redeem($cashier, $code));

        $this->assertSame(1, PasswordRecoveryCode::query()
            ->where('user_id', $cashier->id)
            ->whereNotNull('used_at')
            ->count());
        $this->assertTrue($cashier->refresh()->must_change_password);
    }

    public function test_cashier_can_log_in_with_a_recovery_code_and_is_forced_to_change_password(): void
    {
        $cashier = $this->staff();
        $code = app(RecoveryCodeService::class)->generate($cashier)[0];

        $this->post(route('kasir.login.recovery.attempt'), [
            'email' => $cashier->email,
            'recovery_code' => $code,
        ])->assertRedirect(route('kasir.order.create'));

        $this->assertAuthenticatedAs($cashier, 'web');
        $this->assertTrue($cashier->refresh()->must_change_password);

        $this->get(route('kasir.order.create'))
            ->assertRedirect(route('password.change'));
    }

    public function test_invalid_recovery_code_does_not_log_in(): void
    {
        $cashier = $this->staff();
        app(RecoveryCodeService::class)->generate($cashier);

        $this->from(route('kasir.login.recovery'))
            ->post(route('kasir.login.recovery.attempt'), [
                'email' => $cashier->email,
                'recovery_code' => 'AAAA-BBBB-CCCC',
            ])
            ->assertRedirect(route('kasir.login.recovery'))
            ->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_admin_can_regenerate_recovery_codes_from_the_user_table(): void
    {
        $admin = $this->staff(UserRole::Admin);
        $cashier = $this->staff();
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('recovery_codes')->table($cashier))
            ->assertNotified('Kode pemulihan baru');

        $this->assertSame(8, PasswordRecoveryCode::query()->where('user_id', $cashier->id)->count());
    }

    public function test_recovery_codes_command_generates_the_requested_number_of_codes(): void
    {
        $cashier = $this->staff();

        $this->artisan('recovery-codes:generate', [
            'email' => $cashier->email,
            '--count' => 4,
        ])->assertSuccessful();

        $this->assertSame(4, PasswordRecoveryCode::query()->where('user_id', $cashier->id)->count());
    }
}
