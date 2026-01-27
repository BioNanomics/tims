<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Database\Seeder;

class TrustSeeder extends Seeder
{
    /**
     * Seed trust relationships for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();
        $teamBeta = Location::where('name', 'Team Beta')->first();

        // Approved: Central Supply <-> Team Alpha
        // WITH INVENTORY BROWSING ENABLED (for shopping cart feature testing)
        TrustRelationship::updateOrCreate(
            [
                'requester_location_id' => $teamAlpha->id,
                'requested_location_id' => $supplier->id,
            ],
            [
                'status' => 'approved',
                'requested_at' => now()->subDays(30),
                'responded_at' => now()->subDays(29),
                'balance' => 0,
                'requester_charge_setting' => 'never',
                'requested_charge_setting' => 'never',
                // Enable inventory browsing in both directions
                'requester_allow_inventory_browsing' => true,  // Team Alpha allows Central Supply to browse
                'requested_allow_inventory_browsing' => true,  // Central Supply allows Team Alpha to browse
            ]
        );

        // Approved: Central Supply <-> Team Beta
        // WITH INVENTORY BROWSING ENABLED (for shopping cart feature testing)
        TrustRelationship::updateOrCreate(
            [
                'requester_location_id' => $teamBeta->id,
                'requested_location_id' => $supplier->id,
            ],
            [
                'status' => 'approved',
                'requested_at' => now()->subDays(25),
                'responded_at' => now()->subDays(24),
                'balance' => 0,
                'requester_charge_setting' => 'never',
                'requested_charge_setting' => 'never',
                // Enable inventory browsing in both directions
                'requester_allow_inventory_browsing' => true,  // Team Beta allows Central Supply to browse
                'requested_allow_inventory_browsing' => true,  // Central Supply allows Team Beta to browse
            ]
        );

        // Pending: Team Alpha <-> Team Beta (for testing approval flow)
        TrustRelationship::updateOrCreate(
            [
                'requester_location_id' => $teamAlpha->id,
                'requested_location_id' => $teamBeta->id,
            ],
            [
                'status' => 'pending',
                'requested_at' => now()->subDays(2),
            ]
        );
    }
}

