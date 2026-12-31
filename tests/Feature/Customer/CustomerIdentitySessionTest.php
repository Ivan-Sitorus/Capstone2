<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerIdentitySessionTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '081200000123';

    private function makeTable(int $number = 1): CafeTable
    {
        return CafeTable::create(['table_number' => $number]);
    }

    private function makeMenu(int $price = 20000, ?int $discountedPrice = 15000): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => $price,
            'cost_price' => 10000,
            'discounted_price' => $discountedPrice,
            'status' => 'active',
        ]);
    }

    public function test_discount_access_is_null_until_bound_and_rejects_non_boolean_values(): void
    {
        $this->assertNull(CustomerSession::discountAccess());

        CustomerSession::bindDiscountAccess(false);
        $this->assertFalse(CustomerSession::discountAccess());

        CustomerSession::bindDiscountAccess(true);
        $this->assertTrue(CustomerSession::discountAccess());

        session([CustomerSession::DISCOUNT_KEY => '1']);
        $this->assertNull(CustomerSession::discountAccess());
    }

    public function test_has_identity_requires_both_name_and_phone(): void
    {
        $this->assertFalse(CustomerSession::hasIdentity());

        session([CustomerSession::NAME_KEY => 'Budi']);
        $this->assertFalse(CustomerSession::hasIdentity());

        session([CustomerSession::PHONE_KEY => self::PHONE]);
        $this->assertTrue(CustomerSession::hasIdentity());
    }

    public function test_valid_phone_format_accepts_10_to_15_digits_with_trim(): void
    {
        $this->assertFalse(CustomerSession::isValidPhone(null));
        $this->assertTrue(CustomerSession::isValidPhone('0812345678'));
        $this->assertTrue(CustomerSession::isValidPhone(' 081234567890123 '));
        $this->assertFalse(CustomerSession::isValidPhone('0812345678901234'));
    }

    #[DataProvider('invalidPhoneFormats')]
    public function test_invalid_phone_format_does_not_count_as_identity(string $phone): void
    {
        $this->assertFalse(CustomerSession::isValidPhone($phone));

        session([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => $phone,
        ]);

        $this->assertFalse(CustomerSession::hasIdentity());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPhoneFormats(): array
    {
        return [
            'hyphenated' => ['0812-3456-7890'],
            'too short' => ['081234567'],
            'too long' => ['0812000000000001'],
            'letters' => ['0812abc45678'],
            'spaces' => ['0812 3456 7890'],
        ];
    }

    #[DataProvider('invalidPhoneFormats')]
    public function test_canonical_entry_renders_identity_for_invalid_session_phone_and_valid_submit_repairs_it(string $invalidPhone): void
    {
        $table = $this->makeTable(4);

        $this->withSession([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => $invalidPhone,
        ])
            ->get(route('customer.entry', ['meja' => $table->short_code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Identity')
                ->where('customer.name', 'Budi')
                ->where('customer.phone', $invalidPhone)
                ->where('customer.has_identity', false)
            );

        $this->postJson(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => self::PHONE,
            'meja' => $table->short_code,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Identitas tersimpan.')
            ->assertSessionHas(CustomerSession::NAME_KEY, 'Budi')
            ->assertSessionHas(CustomerSession::PHONE_KEY, self::PHONE);

        $this->get(route('customer.entry', ['meja' => $table->short_code]))
            ->assertRedirect(route('customer.menu', ['meja' => $table->short_code]));
    }

    public function test_history_ignores_invalid_session_phone_but_keeps_remembered_order_fallback(): void
    {
        $legacyInvalid = Order::factory()->create([
            'phone' => '0812-3456-7890',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $remembered = Order::factory()->create([
            'phone' => null,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $queried = Order::factory()->create([
            'phone' => '089900000009',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $response = $this->withSession([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => '0812-3456-7890',
            CustomerSession::ORDERS_KEY => [(string) $remembered->id],
        ])
            ->get(route('customer.history', ['phone' => '089900000009']))
            ->assertOk();

        $paginator = $response->inertiaProps('orders');
        $ids = array_column($paginator['data'], 'id');

        $this->assertSame([$remembered->id], $ids);
        $this->assertNotContains($legacyInvalid->id, $ids);
        $this->assertNotContains($queried->id, $ids);
        $this->assertSame(1, $paginator['total']);
    }

    public function test_history_with_only_invalid_session_phone_is_empty_and_ignores_phone_query(): void
    {
        $legacyInvalid = Order::factory()->create([
            'phone' => '0812-3456-7890',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $queried = Order::factory()->create([
            'phone' => '089900000009',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $this->withSession([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => '0812-3456-7890',
        ])
            ->get(route('customer.history', ['phone' => '089900000009']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 0)
                ->where('orders.total', 0)
            );

        $this->assertNotSame($legacyInvalid->id, $queried->id);
    }

    public function test_identity_sync_exposes_existing_orders_in_history_without_creating_a_new_order(): void
    {
        $table = $this->makeTable();
        $pending = Order::factory()->create([
            'phone' => self::PHONE,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $cancelled = Order::factory()->create([
            'phone' => self::PHONE,
            'status' => OrderStatus::Cancelled->value,
            'payment_method' => 'cash',
        ]);
        $other = Order::factory()->create([
            'phone' => '089900000009',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $ordersBefore = Order::query()->count();

        $this->postJson(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => self::PHONE,
            'meja' => $table->short_code,
            'has_discount_access' => true,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Identitas tersimpan.')
            ->assertSessionHas(CustomerSession::NAME_KEY, 'Budi')
            ->assertSessionHas(CustomerSession::PHONE_KEY, self::PHONE)
            ->assertSessionHas(CustomerSession::DISCOUNT_KEY, true)
            ->assertSessionHas(CustomerSession::TABLE_KEY, $table->id);

        $response = $this->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 2)
                ->where('orders.total', 2)
            );

        $paginator = $response->inertiaProps('orders');
        $ids = array_column($paginator['data'], 'id');

        $this->assertEqualsCanonicalizing([$pending->id, $cancelled->id], $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertSame($ordersBefore, Order::query()->count());
    }

    public function test_customer_pages_share_canonical_customer_identity_prop(): void
    {
        $table = $this->makeTable(3);

        $response = $this->withSession([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::DISCOUNT_KEY => true,
            CustomerSession::TABLE_KEY => $table->id,
        ])
            ->get(route('customer.menu'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu/Index')
                ->where('customer.name', 'Budi')
                ->where('customer.phone', self::PHONE)
                ->where('customer.has_discount_access', true)
                ->where('customer.has_identity', true)
                ->where('customer.table_code', $table->short_code)
                ->where('customer.table_number', $table->table_number)
            );

        $keys = array_keys($response->inertiaProps('customer'));
        sort($keys);

        $this->assertSame([
            'has_discount_access',
            'has_identity',
            'name',
            'phone',
            'table_code',
            'table_number',
        ], $keys);
    }

    public function test_customer_prop_defaults_when_no_identity_is_bound(): void
    {
        $this->get(route('customer.entry'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Identity')
                ->where('customer.name', null)
                ->where('customer.phone', null)
                ->where('customer.has_discount_access', false)
                ->where('customer.has_identity', false)
                ->where('customer.table_code', null)
                ->where('customer.table_number', null)
            );
    }

    public function test_public_receipt_does_not_share_customer_identity_or_phone(): void
    {
        $order = Order::factory()->create([
            'phone' => self::PHONE,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $response = $this->withSession([
            CustomerSession::NAME_KEY => 'Budi',
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::DISCOUNT_KEY => true,
        ])
            ->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->missing('customer')
                ->missing('order.phone')
            );

        $this->assertStringNotContainsString(self::PHONE, $response->getContent());
    }

    public function test_checkout_uses_server_identity_and_discount_over_tampered_payload(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(20000, 15000);

        $response = $this->withSession([
            CustomerSession::NAME_KEY => 'Sari',
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::DISCOUNT_KEY => false,
            CustomerSession::TABLE_KEY => $table->id,
        ])->postJson(route('customer.order.store'), [
            'customer_name' => 'Penyusup',
            'phone' => '089900000009',
            'customer_phone' => '089900000009',
            'has_discount_access' => true,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('Sari', $order->customer_name);
        $this->assertSame(self::PHONE, $order->phone);
        $this->assertSame($table->id, $order->table_id);
        $this->assertSame(20000, $order->items()->sole()->unit_price);
        $this->assertSame(20000, $order->total_amount);

        $response->assertSessionHas(CustomerSession::NAME_KEY, 'Sari');
        $response->assertSessionHas(CustomerSession::PHONE_KEY, self::PHONE);
        $response->assertSessionHas(CustomerSession::DISCOUNT_KEY, false);
    }

    public function test_checkout_applies_server_discount_access_when_client_tries_to_disable_it(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(20000, 15000);

        $response = $this->withSession([
            CustomerSession::NAME_KEY => 'Sari',
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::DISCOUNT_KEY => true,
            CustomerSession::TABLE_KEY => $table->id,
        ])->postJson(route('customer.order.store'), [
            'customer_name' => 'Penyusup',
            'phone' => '089900000009',
            'customer_phone' => '089900000009',
            'has_discount_access' => false,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('Sari', $order->customer_name);
        $this->assertSame(self::PHONE, $order->phone);
        $this->assertSame(15000, $order->items()->sole()->unit_price);
        $this->assertSame(15000, $order->total_amount);

        $response->assertSessionHas(CustomerSession::DISCOUNT_KEY, true);
    }

    public function test_checkout_with_identity_but_unset_discount_uses_payload_and_binds_effective_discount(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(20000, 15000);

        $this->withSession([
            CustomerSession::NAME_KEY => 'Sari',
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::TABLE_KEY => $table->id,
        ])->postJson(route('customer.order.store'), [
            'customer_name' => 'Penyusup',
            'phone' => '089900000009',
            'has_discount_access' => true,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('Sari', $order->customer_name);
        $this->assertSame(self::PHONE, $order->phone);
        $this->assertSame(15000, $order->items()->sole()->unit_price);
        $this->assertSame(15000, $order->total_amount);
        $this->assertTrue(session(CustomerSession::DISCOUNT_KEY));
    }

    public function test_checkout_without_server_identity_falls_back_to_payload_and_binds_full_session(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(20000, 15000);

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), [
                'customer_name' => 'Budi',
                'phone' => self::PHONE,
                'has_discount_access' => true,
                'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
            ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('Budi', $order->customer_name);
        $this->assertSame(self::PHONE, $order->phone);
        $this->assertSame(15000, $order->items()->sole()->unit_price);
        $this->assertSame(30000, $order->total_amount);
        $this->assertSame('Budi', session(CustomerSession::NAME_KEY));
        $this->assertSame(self::PHONE, session(CustomerSession::PHONE_KEY));
        $this->assertTrue(session(CustomerSession::DISCOUNT_KEY));
    }

    public function test_history_includes_remembered_orders_without_phone(): void
    {
        $remembered = Order::factory()->create([
            'phone' => null,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $unrelated = Order::factory()->create([
            'phone' => null,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $remembered->id],
        ])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 1)
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $remembered->id)
            );

        $this->assertNotSame($remembered->id, $unrelated->id);
    }

    public function test_history_combines_bound_phone_and_remembered_orders_while_ignoring_phone_query(): void
    {
        $byPhone = Order::factory()->create([
            'phone' => self::PHONE,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $remembered = Order::factory()->create([
            'phone' => null,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $other = Order::factory()->create([
            'phone' => '089900000009',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $response = $this->withSession([
            CustomerSession::PHONE_KEY => self::PHONE,
            CustomerSession::ORDERS_KEY => [(string) $remembered->id],
        ])
            ->get(route('customer.history', ['phone' => '089900000009']))
            ->assertOk();

        $paginator = $response->inertiaProps('orders');
        $ids = array_column($paginator['data'], 'id');

        $this->assertEqualsCanonicalizing([$byPhone->id, $remembered->id], $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertSame(2, $paginator['total']);
    }

    public function test_history_remembered_fallback_still_ignores_phone_query(): void
    {
        $remembered = Order::factory()->create([
            'phone' => null,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);
        $queried = Order::factory()->create([
            'phone' => '089900000009',
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $response = $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $remembered->id],
        ])
            ->get(route('customer.history', ['phone' => '089900000009']))
            ->assertOk();

        $paginator = $response->inertiaProps('orders');
        $ids = array_column($paginator['data'], 'id');

        $this->assertSame([$remembered->id], $ids);
        $this->assertNotContains($queried->id, $ids);
    }

    public function test_receipt_marks_existing_phone_orders_as_owned_after_identity_sync(): void
    {
        $order = Order::factory()->create([
            'phone' => self::PHONE,
            'status' => OrderStatus::Pending->value,
            'payment_method' => 'cash',
        ]);

        $this->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isOwner', false));

        $this->postJson(route('customer.identity.submit'), [
            'customer_name' => 'Budi',
            'phone' => self::PHONE,
        ])->assertOk();

        $this->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isOwner', true));
    }
}
