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
            'contact_name' => 'Sales Team',
            'email' => 'sales@revrobotics.com',
            'phone' => '844-738-7626',
            'website' => 'https://www.revrobotics.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'AndyMark',
            'contact_name' => 'Customer Service',
            'email' => 'sales@andymark.com',
            'phone' => '765-868-4779',
            'website' => 'https://www.andymark.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'VEX Robotics',
            'contact_name' => 'Support',
            'email' => 'support@vexrobotics.com',
            'phone' => '903-453-0802',
            'website' => 'https://www.vexrobotics.com',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Vendor::create([
            'name' => 'West Coast Products',
            'contact_name' => 'Sales',
            'email' => 'info@wcproducts.com',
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

