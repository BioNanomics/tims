<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\TrustRelationship>
 */
class TrustRelationshipFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'requester_location_id' => \App\Models\Location::factory(),
            'requested_location_id' => \App\Models\Location::factory(),
            'status' => 'pending',
            'requested_at' => now(),
            'responded_at' => null,
            'revoked_at' => null,
            'revoked_by_location_id' => null,
        ];
    }
}
