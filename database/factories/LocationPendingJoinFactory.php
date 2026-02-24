<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\LocationPendingJoin>
 */
class LocationPendingJoinFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'type' => 'join_link_request',
            'email' => fake()->safeEmail(),
            'token' => bin2hex(random_bytes(32)),
            'user_id' => User::factory(),
            'status' => 'pending',
            'role' => 'member',
            'expires_at' => now()->addDays(7),
        ];
    }
}
