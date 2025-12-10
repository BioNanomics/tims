<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ItemCheckout>
 */
class ItemCheckoutFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'item_id' => \App\Models\Item::factory(),
            'user_id' => \App\Models\User::factory(),
            'quantity' => fake()->numberBetween(1, 10),
            'checked_out_at' => now(),
            'expected_return_at' => fake()->optional()->dateTimeBetween('now', '+30 days'),
            'returned_at' => null,
            'notes' => fake()->optional()->sentence(),
        ];
    }
}
