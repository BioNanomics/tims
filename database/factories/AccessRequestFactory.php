<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AccessRequest>
 */
class AccessRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => \App\Models\User::factory(),
            'location_id' => \App\Models\Location::factory(),
            'status' => 'pending',
            'message' => fake()->optional()->sentence(),
            'responded_by' => null,
            'responded_at' => null,
        ];
    }
}
