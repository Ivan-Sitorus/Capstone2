<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Support\CustomerSession;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * H7: the customer API bucket belongs to the scanned table or an identified
 * session, not to the proxy IP. Two tables from the same ingress address must
 * not share one 60/minute budget, and an anonymous caller cannot mint a fresh
 * bucket by rotating the session cookie.
 */
class CustomerRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_api_buckets_are_per_table_in_the_same_session(): void
    {
        $first = CafeTable::create(['table_number' => 1]);
        $second = CafeTable::create(['table_number' => 2]);

        $this->withSession([CustomerSession::TABLE_KEY => $first->getKey()]);

        // Empty payload reaches validation (422) while consuming the bucket.
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->postJson(route('customer.order.store'), [])
                ->assertStatus(422);
        }

        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(429);

        // Same browser session, different scanned table: fresh bucket.
        session([CustomerSession::TABLE_KEY => $second->getKey()]);

        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(422);

        // The first table remains exhausted.
        session([CustomerSession::TABLE_KEY => $first->getKey()]);

        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(429);
    }

    public function test_unidentified_requests_share_one_bucket_when_the_session_cookie_rotates(): void
    {
        $cookieName = (string) config('session.cookie');

        $this->withCredentials();

        // No table or customer identity is bound. Every request presents a
        // brand-new session id, the same thing an anonymous caller does by
        // dropping the cookie. The limiter must keep counting into one bucket.
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->withUnencryptedCookie($cookieName, $this->encryptedSessionCookie(Str::random(40)));

            // Empty payload reaches validation (422) while consuming the bucket.
            $this->postJson(route('customer.order.store'), [])
                ->assertStatus(422);
        }

        $this->withUnencryptedCookie($cookieName, $this->encryptedSessionCookie(Str::random(40)));

        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(429);
    }

    public function test_identified_session_keeps_its_own_session_bound_bucket(): void
    {
        $cookieName = (string) config('session.cookie');

        $this->withCredentials();
        $this->withUnencryptedCookie($cookieName, $this->encryptedSessionCookie(Str::random(40)));
        $this->withSession([CustomerSession::PHONE_KEY => '081200000001']);

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->postJson(route('customer.order.store'), [])
                ->assertStatus(422);
        }

        $this->postJson(route('customer.order.store'), [])
            ->assertStatus(429);
    }

    private function encryptedSessionCookie(string $sessionId): string
    {
        $cookieName = (string) config('session.cookie');
        $encrypter = $this->app['encrypter'];

        return $encrypter->encrypt(
            CookieValuePrefix::create($cookieName, $encrypter->getKey()).$sessionId,
            false,
        );
    }
}
