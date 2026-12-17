<?php

namespace Tests\Feature\Seeding;

use App\Enums\BatchMode;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Order;
use App\Models\User;
use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Factory contracts: each factory must be able to create a schema-valid row
 * on its own, and OrderFactory must use the application code generator.
 */
class FactoryValidityTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_factory_creates_a_valid_row_standalone(): void
    {
        $user = User::factory()->create();

        $this->assertSame(UserRole::Cashier, $user->role);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotEmpty($user->email);
        $this->assertNotEmpty($user->public_id);

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'inactive']);
        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertSame(UserStatus::Inactive, $admin->status);
    }

    public function test_ingredient_factory_creates_a_valid_row_standalone(): void
    {
        $ingredient = Ingredient::factory()->create();

        $this->assertSame(BatchMode::Fefo, $ingredient->batch_mode);
        $this->assertNotEmpty($ingredient->unit);
        $this->assertNotEmpty($ingredient->public_id);

        $fifo = Ingredient::factory()->create(['batch_mode' => 'fifo']);
        $this->assertSame(BatchMode::Fifo, $fifo->batch_mode);
    }

    public function test_ingredient_batch_factory_creates_a_valid_row_standalone(): void
    {
        $batch = IngredientBatch::factory()->create();

        $this->assertInstanceOf(Ingredient::class, $batch->ingredient);
        $this->assertSame(PaymentStatus::Unpaid, $batch->payment_status);
        $this->assertEqualsWithDelta((float) $batch->quantity, (float) $batch->initial_quantity, 0.0001);
        $this->assertMatchesRegularExpression('/^BAT-\d{6}-\d{3}$/', (string) $batch->batch_code);

        $paid = IngredientBatch::factory()->create([
            'quantity' => 12.5,
            'payment_status' => 'paid',
        ]);
        $this->assertSame(PaymentStatus::Paid, $paid->payment_status);
        $this->assertEqualsWithDelta(12.5, (float) $paid->initial_quantity, 0.0001);
    }

    public function test_order_factory_uses_the_application_order_code_format(): void
    {
        $order = Order::factory()->create();

        $this->assertMatchesRegularExpression('/^ORD-\d{6}-\d{4}$/', $order->order_code);
        $this->assertSame(now()->format('dmy'), substr($order->order_code, 4, 6));
        $this->assertTrue(PublicId::isValid($order->public_id));
        $this->assertSame(36, strlen($order->public_id));

        $firstSuffix = (int) substr($order->order_code, -4);
        $second = Order::factory()->create();
        $this->assertSame($firstSuffix + 1, (int) substr($second->order_code, -4));

        $explicit = Order::factory()->create(['order_code' => 'ORD-CUSTOM-0001']);
        $this->assertSame('ORD-CUSTOM-0001', $explicit->order_code);
    }
}
