<?php

namespace Database\Factories;

use App\Models\Transfer;
use Illuminate\Database\Eloquent\Factories\Factory;

class TransferItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'transfer_id' => Transfer::factory(),
            'quantity' => fake()->numberBetween(1, 50),
            'quantity_approved' => null,
            'merged' => false,
            'source_item_name' => fake()->words(3, true),
            'destination_item_name' => fake()->words(3, true),
            'transfer_type' => 'permanent',
            'expected_return_at' => null,
            'actual_return_at' => null,
        ];
    }

    /**
     * Indicate that the transfer item is a loan.
     */
    public function loan(): static
    {
        return $this->state(fn (array $attributes) => [
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);
    }

    /**
     * Indicate that the transfer item is permanent.
     */
    public function permanent(): static
    {
        return $this->state(fn (array $attributes) => [
            'transfer_type' => 'permanent',
            'expected_return_at' => null,
        ]);
    }

    /**
     * Indicate that the quantity has been approved.
     */
    public function approved(int $quantity = null): static
    {
        return $this->state(fn (array $attributes) => [
            'quantity_approved' => $quantity ?? $attributes['quantity'],
        ]);
    }
}

