<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Seed users for testing.
     */
    public function run(): void
    {
        // Global Admin
        User::create([
            'name' => 'System Admin',
            'email' => 'admin@tims.local',
            'password' => Hash::make('password'),
            'is_admin' => true,
            'email_verified_at' => now(),
        ]);

        // Team Alpha users
        User::create([
            'name' => 'Alpha Admin',
            'email' => 'team1-owner@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Alpha Admin 2',
            'email' => 'team1-admin@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Alpha Member',
            'email' => 'team1-member@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Team Beta users
        User::create([
            'name' => 'Beta Admin',
            'email' => 'team2-owner@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Beta Member',
            'email' => 'team2-member@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        // Supplier users
        User::create([
            'name' => 'Supply Manager',
            'email' => 'supplier-owner@tims.local',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);
    }
}

