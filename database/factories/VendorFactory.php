<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class VendorFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'customer_service_email' => fake()->optional()->companyEmail(),
            'customer_service_phone' => fake()->optional()->phoneNumber(),
            'sales_email' => fake()->optional()->companyEmail(),
            'sales_phone' => fake()->optional()->phoneNumber(),
            'website' => fake()->optional()->url(),
            'location_id' => Location::factory(),
            'is_global' => false,
            'created_by_user_id' => User::factory(),
            'global_approval_status' => null,
        ];
    }

    /**
     * Indicate that the vendor is global.
     */
    public function global(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_global' => true,
            'location_id' => null,
            'global_approval_status' => 'approved',
        ]);
    }

    /**
     * Indicate that the vendor is pending global approval.
     */
    public function pendingApproval(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_global' => false,
            'global_approval_status' => 'pending',
            'global_approval_requested_at' => now(),
        ]);
    }
}

