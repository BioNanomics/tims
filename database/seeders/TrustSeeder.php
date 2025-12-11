<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\TrustAccount;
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
        $trust1 = TrustRelationship::create([
            'requester_location_id' => $teamAlpha->id,
            'requested_location_id' => $supplier->id,
            'status' => 'approved',
            'requested_at' => now()->subDays(30),
            'responded_at' => now()->subDays(29),
        ]);

        // Create bidirectional trust accounts
        TrustAccount::create([
            'location_id' => $supplier->id,
            'trusted_location_id' => $teamAlpha->id,
            'balance' => 0,
        ]);
        TrustAccount::create([
            'location_id' => $teamAlpha->id,
            'trusted_location_id' => $supplier->id,
            'balance' => 0,
        ]);

        // Approved: Central Supply <-> Team Beta
        $trust2 = TrustRelationship::create([
            'requester_location_id' => $teamBeta->id,
            'requested_location_id' => $supplier->id,
            'status' => 'approved',
            'requested_at' => now()->subDays(25),
            'responded_at' => now()->subDays(24),
        ]);

        TrustAccount::create([
            'location_id' => $supplier->id,
            'trusted_location_id' => $teamBeta->id,
            'balance' => 0,
        ]);
        TrustAccount::create([
            'location_id' => $teamBeta->id,
            'trusted_location_id' => $supplier->id,
            'balance' => 0,
        ]);

        // Pending: Team Alpha <-> Team Beta (for testing approval flow)
        TrustRelationship::create([
            'requester_location_id' => $teamAlpha->id,
            'requested_location_id' => $teamBeta->id,
            'status' => 'pending',
            'requested_at' => now()->subDays(2),
        ]);
    }
}

