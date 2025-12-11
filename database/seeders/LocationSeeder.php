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
        // Central Supply (Supplier location)
        $supplier = Location::create([
            'name' => 'Central Supply',
            'description' => 'Main warehouse and supplier for all teams. Provisions inventory to robotics teams.',
            'contact_email' => 'supply@tims.local',
            'contact_phone' => '555-0100',
            'balance' => 0,
            'charge_for_transfers' => true,
            'is_supplier' => true,
        ]);

        // Team Alpha
        $teamAlpha = Location::create([
            'name' => 'Team Alpha',
            'description' => 'First Robotics Competition Team #1234',
            'contact_email' => 'team1@tims.local',
            'contact_phone' => '555-0101',
            'balance' => 5000.00,
            'charge_for_transfers' => true,
            'is_supplier' => false,
        ]);

        // Team Beta
        $teamBeta = Location::create([
            'name' => 'Team Beta',
            'description' => 'First Robotics Competition Team #5678',
            'contact_email' => 'team2@tims.local',
            'contact_phone' => '555-0102',
            'balance' => 3000.00,
            'charge_for_transfers' => true,
            'is_supplier' => false,
        ]);

        // Assign users to locations
        $supplierOwner = User::where('email', 'supplier-owner@tims.local')->first();
        $supplier->addUser($supplierOwner, 'owner');

        $team1Owner = User::where('email', 'team1-owner@tims.local')->first();
        $team1Admin = User::where('email', 'team1-admin@tims.local')->first();
        $team1Member = User::where('email', 'team1-member@tims.local')->first();
        $teamAlpha->addUser($team1Owner, 'owner');
        $teamAlpha->addUser($team1Admin, 'admin');
        $teamAlpha->addUser($team1Member, 'member');

        $team2Owner = User::where('email', 'team2-owner@tims.local')->first();
        $team2Member = User::where('email', 'team2-member@tims.local')->first();
        $teamBeta->addUser($team2Owner, 'owner');
        $teamBeta->addUser($team2Member, 'member');
    }
}

