<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;

class PurchaseOrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'vendor_id' => Vendor::factory(),
            'status' => PurchaseOrder::STATUS_DRAFT,
            'order_date' => now(),
            'ordered_by' => User::factory(),
        ];
    }
}

