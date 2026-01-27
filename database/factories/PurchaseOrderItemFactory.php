<?php

namespace Database\Factories;

use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

class PurchaseOrderItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'purchase_order_id' => PurchaseOrder::factory(),
            'item_name' => fake()->words(3, true),
            'quantity_ordered' => fake()->numberBetween(1, 100),
            'quantity_received' => 0,
            'unit_cost' => fake()->randomFloat(2, 1, 100),
        ];
    }
}

