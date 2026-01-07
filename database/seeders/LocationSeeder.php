<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Seeder;

class LocationSeeder extends Seeder
{
    /**
     * Seed locations for testing.
     */
    public function run(): void
    {
        // Central Supply - Uses hierarchical storage locations
        $supplier = Location::create([
            'name' => 'Central Supply',
            'description' => 'Main warehouse and supplier for all teams. Provisions inventory to robotics teams.',
            'contact_email' => 'supply@tims.local',
            'contact_phone' => '555-0100',
            'storage_location_mode' => 'hierarchy',
        ]);

        // Team Alpha - Uses both freeform and hierarchical storage
        $teamAlpha = Location::create([
            'name' => 'Team Alpha',
            'description' => 'First Robotics Competition Team #1234',
            'contact_email' => 'team1@tims.local',
            'contact_phone' => '555-0101',
            'storage_location_mode' => 'both',
        ]);

        // Team Beta - Uses freeform storage locations
        $teamBeta = Location::create([
            'name' => 'Team Beta',
            'description' => 'First Robotics Competition Team #5678',
            'contact_email' => 'team2@tims.local',
            'contact_phone' => '555-0102',
            'storage_location_mode' => 'freeform',
        ]);

        // Assign users to locations
        $supplierAdmin = User::where('email', 'supplier-owner@tims.local')->first();
        $supplier->addUser($supplierAdmin, 'admin');

        $team1Admin = User::where('email', 'team1-owner@tims.local')->first();
        $team1Admin2 = User::where('email', 'team1-admin@tims.local')->first();
        $team1Member = User::where('email', 'team1-member@tims.local')->first();
        $teamAlpha->addUser($team1Admin, 'admin');
        $teamAlpha->addUser($team1Admin2, 'admin');
        $teamAlpha->addUser($team1Member, 'member');

        $team2Admin = User::where('email', 'team2-owner@tims.local')->first();
        $team2Member = User::where('email', 'team2-member@tims.local')->first();
        $teamBeta->addUser($team2Admin, 'admin');
        $teamBeta->addUser($team2Member, 'member');
    }
}

