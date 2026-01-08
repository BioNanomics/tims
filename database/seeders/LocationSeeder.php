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

        // =====================================================
        // ASSIGN USERS TO CENTRAL SUPPLY
        // =====================================================
        $supplyAdmin = User::where('email', 'supply-admin@tims.local')->first();
        $supplyInvMgr = User::where('email', 'supply-invmgr@tims.local')->first();
        $supplyMember = User::where('email', 'supply-member@tims.local')->first();

        $supplier->addUser($supplyAdmin, 'admin');
        $supplier->addUser($supplyInvMgr, 'inventory_manager');
        $supplier->addUser($supplyMember, 'member');

        // Add multi-location user to Central Supply
        $multiLocationUser = User::where('email', 'multi-location@tims.local')->first();
        $supplier->addUser($multiLocationUser, 'inventory_manager');

        // =====================================================
        // ASSIGN USERS TO TEAM ALPHA
        // =====================================================
        $alphaAdmin = User::where('email', 'alpha-admin@tims.local')->first();
        $alphaAdmin2 = User::where('email', 'alpha-admin2@tims.local')->first();
        $alphaInvMgr = User::where('email', 'alpha-invmgr@tims.local')->first();
        $alphaInvMgr2 = User::where('email', 'alpha-invmgr2@tims.local')->first();
        $alphaMember = User::where('email', 'alpha-member@tims.local')->first();
        $alphaMember2 = User::where('email', 'alpha-member2@tims.local')->first();

        $teamAlpha->addUser($alphaAdmin, 'admin');
        $teamAlpha->addUser($alphaAdmin2, 'admin');
        $teamAlpha->addUser($alphaInvMgr, 'inventory_manager');
        $teamAlpha->addUser($alphaInvMgr2, 'inventory_manager');
        $teamAlpha->addUser($alphaMember, 'member');
        $teamAlpha->addUser($alphaMember2, 'member');

        // Add multi-location user to Team Alpha
        $teamAlpha->addUser($multiLocationUser, 'inventory_manager');

        // =====================================================
        // ASSIGN USERS TO TEAM BETA
        // =====================================================
        $betaAdmin = User::where('email', 'beta-admin@tims.local')->first();
        $betaAdmin2 = User::where('email', 'beta-admin2@tims.local')->first();
        $betaInvMgr = User::where('email', 'beta-invmgr@tims.local')->first();
        $betaInvMgr2 = User::where('email', 'beta-invmgr2@tims.local')->first();
        $betaMember = User::where('email', 'beta-member@tims.local')->first();
        $betaMember2 = User::where('email', 'beta-member2@tims.local')->first();

        $teamBeta->addUser($betaAdmin, 'admin');
        $teamBeta->addUser($betaAdmin2, 'admin');
        $teamBeta->addUser($betaInvMgr, 'inventory_manager');
        $teamBeta->addUser($betaInvMgr2, 'inventory_manager');
        $teamBeta->addUser($betaMember, 'member');
        $teamBeta->addUser($betaMember2, 'member');

        // Add multi-location user to Team Beta
        $teamBeta->addUser($multiLocationUser, 'inventory_manager');
    }
}

