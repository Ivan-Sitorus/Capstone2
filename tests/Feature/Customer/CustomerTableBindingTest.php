<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerTableBindingTest extends TestCase
{
    use RefreshDatabase;

    private function makeMenu(): Menu
    {
        $category = Category::create(['name' => 'Kopi']);

        return Menu::create([
            'category_id' => $category->id,
            'name' => 'Espresso',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function payload(Menu $menu, array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Budi',
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ], $overrides);
    }

    public function test_order_binds_the_table_from_the_verified_short_code(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        $menu = $this->makeMenu();

        $this->postJson(route('customer.order.store'), $this->payload($menu, [
            'table_code' => $table->short_code,
        ]))->assertCreated();

        $order = Order::firstOrFail();
        $this->assertSame($table->id, $order->table_id);
        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
    }

    public function test_order_rejects_a_client_supplied_numeric_table_id(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        $other = CafeTable::create(['table_number' => 2]);
        $menu = $this->makeMenu();

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), $this->payload($menu, [
                'table_id' => $other->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('table_id');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_session_table_wins_over_a_tampered_table_code(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        $other = CafeTable::create(['table_number' => 2]);
        $menu = $this->makeMenu();

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), $this->payload($menu, [
                'table_code' => $other->short_code,
            ]))
            ->assertCreated();

        $this->assertSame($table->id, Order::firstOrFail()->table_id);
    }

    public function test_order_without_a_verified_table_is_rejected(): void
    {
        $menu = $this->makeMenu();

        $this->postJson(route('customer.order.store'), $this->payload($menu))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('table_code');

        $this->postJson(route('customer.order.store'), $this->payload($menu, [
            'table_code' => 'zzzzzzzz',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('table_code');
    }

    public function test_identity_submit_binds_the_table_and_keeps_the_short_code_in_the_redirect(): void
    {
        $table = CafeTable::create(['table_number' => 3]);

        $this->post(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
        ])->assertRedirect(route('customer.menu', ['meja' => $table->short_code]));

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
        $this->assertSame('Budi', session(CustomerSession::NAME_KEY));
        $this->assertSame('081200000001', session(CustomerSession::PHONE_KEY));
        $this->assertFalse(session(CustomerSession::DISCOUNT_KEY));
        $this->assertTrue(CustomerSession::hasIdentity());
        $this->assertFalse(CustomerSession::discountAccess());
    }

    public function test_identity_submit_accepts_the_meja_alias(): void
    {
        $table = CafeTable::create(['table_number' => 4]);

        $this->post(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'meja' => $table->short_code,
        ])->assertRedirect(route('customer.menu', ['meja' => $table->short_code]));

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
        $this->assertSame('Budi', session(CustomerSession::NAME_KEY));
        $this->assertSame('081200000001', session(CustomerSession::PHONE_KEY));
        $this->assertFalse(session(CustomerSession::DISCOUNT_KEY));
    }

    public function test_identity_submit_returns_json_and_binds_discount_for_axios_clients(): void
    {
        $table = CafeTable::create(['table_number' => 7]);

        $this->postJson(route('customer.identity.submit'), [
            'customer_name' => 'Sari',
            'phone' => '081200000002',
            'meja' => $table->short_code,
            'has_discount_access' => true,
        ])
            ->assertOk()
            ->assertExactJson(['message' => 'Identitas tersimpan.'])
            ->assertSessionHas(CustomerSession::NAME_KEY, 'Sari')
            ->assertSessionHas(CustomerSession::PHONE_KEY, '081200000002')
            ->assertSessionHas(CustomerSession::DISCOUNT_KEY, true)
            ->assertSessionHas(CustomerSession::TABLE_KEY, $table->id);
    }

    public function test_identity_submit_requires_phone(): void
    {
        $table = CafeTable::create(['table_number' => 8]);

        $this->post(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'table_code' => $table->short_code,
        ])->assertSessionHasErrors('phone');

        $this->assertNull(session(CustomerSession::NAME_KEY));
        $this->assertNull(session(CustomerSession::PHONE_KEY));
        $this->assertNull(session(CustomerSession::DISCOUNT_KEY));
        $this->assertNull(session(CustomerSession::TABLE_KEY));
    }

    public function test_identity_submit_explains_the_phone_format_when_rejecting_a_short_number(): void
    {
        $table = CafeTable::create(['table_number' => 5]);

        $this->post(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => '0812345',
            'table_code' => $table->short_code,
        ])->assertSessionHasErrors([
            'phone' => 'Nomor telepon harus 10–15 digit angka, contoh 081234567890.',
        ]);

        $this->assertNull(session(CustomerSession::PHONE_KEY));
        $this->assertNull(session(CustomerSession::DISCOUNT_KEY));
    }

    public function test_order_submit_explains_the_phone_format_when_rejecting_a_short_number(): void
    {
        $table = CafeTable::create(['table_number' => 6]);
        $menu = $this->makeMenu();

        $this->postJson(route('customer.order.store'), $this->payload($menu, [
            'phone' => '0812345',
            'table_code' => $table->short_code,
        ]))
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.phone.0',
                'Nomor telepon harus 10–15 digit angka, contoh 081234567890.',
            );

        $this->assertDatabaseCount('orders', 0);
    }
}
