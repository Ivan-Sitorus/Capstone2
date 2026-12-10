<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\CashierPasswordReset;
use App\Profiles\ProfileManager;
use App\Services\Auth\PasswordResetService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(array $attributes = []): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
            ...$attributes,
        ]);
    }

    public function test_password_reset_tokens_table_is_created(): void
    {
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('password_reset_tokens'));
    }

    public function test_cashier_receives_a_queued_reset_notification(): void
    {
        Notification::fake();
        $cashier = $this->cashier();

        $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => $cashier->email])
            ->assertRedirect(route('kasir.forgot'))
            ->assertSessionHas('status');

        Notification::assertSentTo($cashier, CashierPasswordReset::class);
        $this->assertInstanceOf(
            ShouldQueue::class,
            new CashierPasswordReset('token'),
        );
    }

    public function test_vps_profile_keeps_reset_notification_on_the_queue(): void
    {
        $this->useProfile('vps');
        $cashier = $this->cashier();

        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('send')->once();
        $dispatcher->shouldNotReceive('sendNow');
        $this->app->instance(Dispatcher::class, $dispatcher);

        app(PasswordResetService::class)->sendCashierLink($cashier->email);

        $this->assertDatabaseHas('audit_events', [
            'event' => 'password.reset_link_sent',
            'subject_id' => $cashier->getKey(),
        ]);
    }

    public function test_vercel_profile_sends_reset_notification_immediately(): void
    {
        $this->useProfile('vercel');
        $cashier = $this->cashier();

        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('sendNow')->once();
        $dispatcher->shouldNotReceive('send');
        $this->app->instance(Dispatcher::class, $dispatcher);

        app(PasswordResetService::class)->sendCashierLink($cashier->email);

        $this->assertDatabaseHas('audit_events', [
            'event' => 'password.reset_link_sent',
            'subject_id' => $cashier->getKey(),
        ]);
    }

    public function test_mail_transport_failure_keeps_the_generic_response_and_records_audit(): void
    {
        $this->useProfile('vercel');
        $cashier = $this->cashier();

        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('sendNow')->once()->andThrow(
            new TransportException("Rejected recipient {$cashier->email}"),
        );
        $dispatcher->shouldNotReceive('send');
        $this->app->instance(Dispatcher::class, $dispatcher);

        Log::spy();

        $known = $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => $cashier->email]);

        // A broken transport must not surface as a 500 for a known address;
        // that would make the known and unknown cases distinguishable.
        $known->assertRedirect(route('kasir.forgot'))
            ->assertSessionHas('status');

        // The audit row is recorded even though delivery failed.
        $this->assertDatabaseHas('audit_events', [
            'event' => 'password.reset_link_sent',
            'subject_id' => $cashier->getKey(),
        ]);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($cashier): bool {
            $encoded = json_encode($context);

            return $message === 'auth.password_reset.mail_failed'
                && ($context['user_id'] ?? null) === $cashier->getKey()
                && ! str_contains((string) $encoded, $cashier->email);
        });

        $unknown = $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => 'missing@example.test']);

        $unknown->assertRedirect(route('kasir.forgot'))
            ->assertSessionHas('status');

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(
            $known->getSession()->get('status'),
            $unknown->getSession()->get('status'),
        );
    }

    public function test_unknown_email_returns_the_same_generic_response_without_sending_mail(): void
    {
        Notification::fake();

        $known = $this->cashier();
        $knownResponse = $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => $known->email]);

        $unknownResponse = $this->from(route('kasir.forgot'))
            ->post(route('kasir.forgot.send'), ['email' => 'missing@example.test']);

        $unknownResponse->assertRedirect(route('kasir.forgot'))
            ->assertSessionHas('status');

        $this->assertSame($knownResponse->getStatusCode(), $unknownResponse->getStatusCode());
        $this->assertSame(
            $knownResponse->getSession()->get('status'),
            $unknownResponse->getSession()->get('status'),
        );
        Notification::assertSentTo($known, CashierPasswordReset::class);
        Notification::assertSentTimes(CashierPasswordReset::class, 1);
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        $cashier = $this->cashier();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('kasir.forgot.send'), ['email' => $cashier->email])
                ->assertStatus(302);
        }

        $this->post(route('kasir.forgot.send'), ['email' => $cashier->email])
            ->assertStatus(429);
    }

    public function test_reset_token_is_single_use(): void
    {
        $cashier = $this->cashier();
        $token = Password::broker()->createToken($cashier);

        $this->post(route('kasir.reset.submit'), [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('kasir.login'));

        $cashier->refresh();
        $this->assertTrue(Hash::check('new-password-123', $cashier->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $cashier->email]);

        $this->post(route('kasir.reset.submit'), [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'another-password-456',
            'password_confirmation' => 'another-password-456',
        ])->assertSessionHasErrors('email');

        $cashier->refresh();
        $this->assertTrue(Hash::check('new-password-123', $cashier->password));
    }

    public function test_expired_reset_token_is_rejected(): void
    {
        $cashier = $this->cashier();
        $token = Password::broker()->createToken($cashier);

        DB::table('password_reset_tokens')
            ->where('email', $cashier->email)
            ->update(['created_at' => now()->subMinutes(61)]);

        $this->post(route('kasir.reset.submit'), [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasErrors('email');

        $cashier->refresh();
        $this->assertTrue(Hash::check('password', $cashier->password));
    }

    public function test_successful_reset_invalidates_existing_sessions(): void
    {
        config(['session.driver' => 'database']);
        $cashier = $this->cashier();
        $token = Password::broker()->createToken($cashier);
        $sessionId = (string) Str::uuid();

        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $cashier->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);

        $this->post(route('kasir.reset.submit'), [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('kasir.login'));

        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
