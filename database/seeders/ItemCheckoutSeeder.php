<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Seeder;

class ItemCheckoutSeeder extends Seeder
{
    /**
     * Seed item checkouts for testing.
     */
    public function run(): void
    {
        $teamAlpha = Location::where('name', 'Team Alpha')->first();
        $teamBeta = Location::where('name', 'Team Beta')->first();

        $team1Member = User::where('email', 'team1-member@tims.local')->first();
        $team1Admin = User::where('email', 'team1-admin@tims.local')->first();
        $team2Member = User::where('email', 'team2-member@tims.local')->first();

        // Get some items from Team Alpha
        $drillBits = Item::where('name', 'Drill Bit Set - Metric')
            ->where('location_id', $teamAlpha->id)->first();
        $teamScrews = Item::where('name', '1/4-20 x 1" Socket Head Screws (50pk)')
            ->where('location_id', $teamAlpha->id)->first();
        $teamAluminumPlate = Item::where('name', 'Aluminum Plate 12x12x0.25"')
            ->where('location_id', $teamAlpha->id)->first();
        $zipTies = Item::where('name', 'Cable Ties 8" (100pk)')
            ->where('location_id', $teamAlpha->id)->first();

        // ========================================
        // Active Checkouts
        // ========================================

        // Active checkout 1 - Drill bits checked out by member
        ItemCheckout::create([
            'item_id' => $drillBits->id,
            'user_id' => $team1Member->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(3),
            'expected_return_at' => now()->addDays(4),
            'notes' => 'Using for robot assembly',
        ]);

        // Active checkout 2 - Screws checked out by admin
        ItemCheckout::create([
            'item_id' => $teamScrews->id,
            'user_id' => $team1Admin->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(1),
            'expected_return_at' => now()->addDays(6),
            'notes' => 'Building intake mechanism',
        ]);

        // Active checkout 3 - Aluminum plate, no expected return date
        ItemCheckout::create([
            'item_id' => $teamAluminumPlate->id,
            'user_id' => $team1Member->id,
            'quantity' => 1,
            'checked_out_at' => now()->subHours(12),
            'expected_return_at' => null,
            'notes' => 'Fabricating custom bracket',
        ]);

        // ========================================
        // Overdue Checkouts
        // ========================================

        // Overdue checkout 1 - Zip ties, 5 days overdue
        ItemCheckout::create([
            'item_id' => $zipTies->id,
            'user_id' => $team1Member->id,
            'quantity' => 3,
            'checked_out_at' => now()->subDays(12),
            'expected_return_at' => now()->subDays(5),
            'notes' => 'Cable management for robot',
        ]);

        // Overdue checkout 2 - Aluminum plate, 2 days overdue
        ItemCheckout::create([
            'item_id' => $teamAluminumPlate->id,
            'user_id' => $team1Admin->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(10),
            'expected_return_at' => now()->subDays(2),
            'notes' => 'Prototype testing',
        ]);

        // ========================================
        // Returned Checkouts (Historical)
        // ========================================

        // Returned checkout 1 - Drill bits returned on time
        ItemCheckout::create([
            'item_id' => $drillBits->id,
            'user_id' => $team1Admin->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(20),
            'expected_return_at' => now()->subDays(13),
            'returned_at' => now()->subDays(14),
            'notes' => 'Drilling holes for mounting',
        ]);

        // Returned checkout 2 - Screws returned late
        ItemCheckout::create([
            'item_id' => $teamScrews->id,
            'user_id' => $team1Member->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(30),
            'expected_return_at' => now()->subDays(23),
            'returned_at' => now()->subDays(20),
            'notes' => 'Assembly work',
        ]);

        // Returned checkout 3 - Zip ties, no expected return date, returned
        ItemCheckout::create([
            'item_id' => $zipTies->id,
            'user_id' => $team1Admin->id,
            'quantity' => 2,
            'checked_out_at' => now()->subDays(15),
            'expected_return_at' => null,
            'returned_at' => now()->subDays(8),
            'notes' => 'Wiring organization',
        ]);

        // Returned checkout 4 - Aluminum plate returned early
        ItemCheckout::create([
            'item_id' => $teamAluminumPlate->id,
            'user_id' => $team1Member->id,
            'quantity' => 1,
            'checked_out_at' => now()->subDays(25),
            'expected_return_at' => now()->subDays(18),
            'returned_at' => now()->subDays(22),
            'notes' => 'Finished fabrication early',
        ]);
    }
}

