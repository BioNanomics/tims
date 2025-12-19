<?php

namespace Database\Factories;

use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\TrustBalanceAdjustmentRequest>
 */
class TrustBalanceAdjustmentRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $relationship = TrustRelationship::factory()->create(['status' => 'approved']);
        $user = User::factory()->create();

        return [
            'trust_relationship_id' => $relationship->id,
            'amount' => fake()->randomFloat(2, 10, 1000),
            'type' => fake()->randomElement(['credit', 'debit']),
            'description' => fake()->sentence(),
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
            'responded_by_user_id' => null,
            'responded_at' => null,
        ];
    }
}
