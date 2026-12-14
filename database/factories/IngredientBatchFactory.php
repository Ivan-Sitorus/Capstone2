<?php

namespace Database\Factories;

use App\Models\Ingredient;
use App\Models\IngredientBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IngredientBatch>
 */
class IngredientBatchFactory extends Factory
{
    public function definition(): array
    {
        $quantity = fake()->randomFloat(2, 0.5, 100);

        return [
            'ingredient_id' => Ingredient::factory(),
            'quantity' => $quantity,
            'initial_quantity' => static fn (array $attributes) => $attributes['quantity'] ?? $quantity,
            'expiry_date' => fake()->optional(0.7)->dateTimeBetween('+1 week', '+6 months'),
            'received_at' => fake()->dateTimeBetween('-1 month', 'now'),
            'total_cost' => fake()->numberBetween(50000, 5000000),
            'payment_status' => 'unpaid',
        ];
    }
}
