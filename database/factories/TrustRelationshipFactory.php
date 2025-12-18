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
            'balance' => 0,
            'requester_charge_setting' => 'ask',
            'requested_charge_setting' => 'ask',
            'notes' => null,
            'emergency_override' => false,
        ];
    }

    /**
     * Indicate that the trust relationship is approved.
     */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'responded_at' => now(),
        ]);
    }

    /**
     * Indicate that the trust relationship is rejected.
     */
    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'rejected',
            'responded_at' => now(),
        ]);
    }

    /**
     * Indicate that the trust relationship is revoked.
     */
    public function revoked(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'revoked_at' => now(),
            'revoked_by_location_id' => $attributes['requester_location_id'],
        ]);
    }
}
