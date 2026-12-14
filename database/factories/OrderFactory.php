<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrderFactory extends Factory
{
    public function definition(): array
    {
        $paymentMethod = fake()->randomElement(['cash', 'qris', 'pay_later']);

        return [
            'customer_name' => fake()->name(),
            'phone' => fake()->optional(0.7)->phoneNumber(),
            'table_id' => null,
            'cashier_id' => User::factory()->state(['role' => 'cashier']),
            'status' => fake()->randomElement(['pending', 'processing', 'completed']),
            'order_type' => fake()->randomElement(['qr', 'cashier']),
            'payment_method' => $paymentMethod,
            'payment_proof' => null,
            'rejection_note' => null,
            'total_amount' => fake()->numberBetween(10000, 200000),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (array $attrs) => [
            'status' => 'pending',
            'payment_method' => 'qris',
        ]);
    }

    public function processing(): static
    {
        return $this->state(fn (array $attrs) => [
            'status' => 'processing',
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attrs) => [
            'status' => 'completed',
        ]);
    }

    public function payLater(): static
    {
        return $this->state(fn (array $attrs) => [
            'payment_method' => 'pay_later',
        ]);
    }
}
