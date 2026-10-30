<?php

namespace Tests\Feature\Customer;

use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerHistoryPaginationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '081200000123';

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => self::PHONE,
            'status' => 'pending',
            'payment_method' => 'cash',
        ], $attributes));
    }

    public function test_customer_history_returns_at_most_25_newest_orders(): void
    {
        $base = now();
        $ids = [];

        for ($i = 0; $i < 30; $i++) {
            $ids[] = $this->makeOrder([
                'created_at' => $base->copy()->subMinutes($i),
                'updated_at' => $base->copy()->subMinutes($i),
            ])->id;
        }

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders', 25)
                ->where('orders.0.id', $ids[0])
                ->where('orders.24.id', $ids[24])
            );
    }

    public function test_customer_history_honours_configured_page_size(): void
    {
        config(['limits.per_page' => 10]);

        for ($i = 0; $i < 14; $i++) {
            $this->makeOrder();
        }

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders', 10));
    }
}
