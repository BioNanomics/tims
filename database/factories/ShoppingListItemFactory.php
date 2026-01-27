<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ShoppingListItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'item_name' => fake()->words(3, true),
            'quantity' => fake()->numberBetween(1, 10),
            'notes' => fake()->optional()->sentence(),
            'product_url' => fake()->optional()->url(),
            'added_by' => User::factory(),
        ];
    }
}

