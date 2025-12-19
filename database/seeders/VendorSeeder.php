<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;

class VendorSeeder extends Seeder
{
    /**
     * Seed vendors for testing.
     */
    public function run(): void
    {
        $admin = User::where('is_admin', true)->first();

        // Global vendors (available to all locations)
        Vendor::create([
            'name' => 'REV Robotics',
            'website' => 'https://www.revrobotics.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'AndyMark',
            'website' => 'https://www.andymark.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'VEX Robotics',
            'website' => 'https://www.vexrobotics.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'West Coast Products',
            'website' => 'https://www.wcproducts.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'McMaster-Carr',
            'website' => 'https://www.mcmaster.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);
    }
}

