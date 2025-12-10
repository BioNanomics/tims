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
        return [
            'location_id' => \App\Models\Location::factory(),
            'name' => fake()->words(3, true),
            'item_number' => fake()->unique()->numerify('ITEM-####'),
            'sku' => fake()->optional()->numerify('SKU-####'),
            'price' => fake()->randomFloat(2, 10, 1000),
            'quantity_on_hand' => fake()->numberBetween(0, 100),
            'restock_threshold' => fake()->numberBetween(5, 20),
            'consumable' => fake()->boolean(),
            'vendor_id' => null,
            'product_link' => fake()->optional()->url(),
            'notes' => fake()->optional()->sentence(),
            'photo_path' => null,
            'storage_location' => fake()->optional()->words(2, true),
            'custom_field_values' => [],
        ];
    }
}
