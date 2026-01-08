<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Seed users for testing.
     *
     * Creates:
     * - 1 Global Admin (system-wide access)
     * - Location Admins (manage users, inventory, transfers, trust relationships)
     * - Inventory Managers (manage inventory and transfers)
     * - Members (view inventory, checkout items)
     */
    public function run(): void
    {
        // =====================================================
        // GLOBAL ADMIN
        // =====================================================
        User::create([
            'name' => 'System Admin',
            'email' => 'admin@tims.local',
            'password' => Hash::make('password'),
            'is_admin' => true,
            'email_verified_at' => now(),
        ]);

        // =====================================================
        // MULTI-LOCATION USER
        // =====================================================
        // User with inventory_manager role at multiple locations
        // (for testing location selector dropdown)
        User::create([
            'name' => 'Multi-Location Manager',
            'email' => 'multi-location@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // =====================================================
        // CENTRAL SUPPLY USERS
        // =====================================================
        // Admin
        User::create([
            'name' => 'Supply Admin',
            'email' => 'supply-admin@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Inventory Manager
        User::create([
            'name' => 'Supply Inventory Manager',
            'email' => 'supply-invmgr@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Member
        User::create([
            'name' => 'Supply Member',
            'email' => 'supply-member@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // =====================================================
        // TEAM ALPHA USERS
        // =====================================================
        // Admins
        User::create([
            'name' => 'Alpha Admin',
            'email' => 'alpha-admin@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Alpha Admin 2',
            'email' => 'alpha-admin2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Inventory Managers
        User::create([
            'name' => 'Alpha Inventory Manager',
            'email' => 'alpha-invmgr@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Alpha Inventory Manager 2',
            'email' => 'alpha-invmgr2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Members
        User::create([
            'name' => 'Alpha Member',
            'email' => 'alpha-member@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Alpha Member 2',
            'email' => 'alpha-member2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // =====================================================
        // TEAM BETA USERS
        // =====================================================
        // Admins
        User::create([
            'name' => 'Beta Admin',
            'email' => 'beta-admin@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Beta Admin 2',
            'email' => 'beta-admin2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Inventory Managers
        User::create([
            'name' => 'Beta Inventory Manager',
            'email' => 'beta-invmgr@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Beta Inventory Manager 2',
            'email' => 'beta-invmgr2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Members
        User::create([
            'name' => 'Beta Member',
            'email' => 'beta-member@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Beta Member 2',
            'email' => 'beta-member2@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);
    }
}

