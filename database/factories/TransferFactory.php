<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Transfer>
 */
class TransferFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_location_id' => \App\Models\Location::factory(),
            'destination_location_id' => \App\Models\Location::factory(),
            'requested_by_user_id' => \App\Models\User::factory(),
            'approved_by_user_id' => null,
            'quantity_requested' => fake()->numberBetween(1, 50),
            'quantity_approved' => null,
            'status' => 'pending',
            'transfer_type' => 'permanent',
            'expected_return_at' => null,
            'actual_return_at' => null,
            'notes' => fake()->optional()->sentence(),
            'trust_account_transaction_id' => null,
        ];
    }
}
