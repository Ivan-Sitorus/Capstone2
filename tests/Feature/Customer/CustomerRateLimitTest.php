<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H7: the customer API bucket belongs to the scanned table or browser session,
 * not to the proxy IP. Two tables from the same ingress address must not share
 * one 60/minute budget.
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
}
