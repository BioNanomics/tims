<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Item>
 */
class ItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $price = fake()->randomFloat(2, 10, 1000);
        // Cost is typically 50-80% of price
        $cost = fake()->optional(0.7)->randomFloat(2, $price * 0.5, $price * 0.8);

        return [
            'location_id' => \App\Models\Location::factory(),
            'name' => fake()->words(3, true),
            'sku' => fake()->optional()->numerify('SKU-####'),
            'price' => $price,
            'cost' => $cost,
            'quantity_on_hand' => fake()->numberBetween(0, 100),
            'restock_threshold' => fake()->numberBetween(5, 20),
            'consumable' => fake()->boolean(),
            'notes' => fake()->optional()->sentence(),
            'photo_path' => null,
            'storage_location' => fake()->optional()->words(2, true),
            'custom_field_values' => [],
        ];
    }
}
