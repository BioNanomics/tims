<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\LocationVendorNote;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Database\Seeder;

class VendorDataSeeder extends Seeder
{
    /**
     * Seed vendor contacts and location-specific vendor notes.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();
        $teamBeta = Location::where('name', 'Team Beta')->first();

        $revRobotics = Vendor::where('name', 'REV Robotics')->first();
        $andyMark = Vendor::where('name', 'AndyMark')->first();
        $wcProducts = Vendor::where('name', 'West Coast Products')->first();
        $vexRobotics = Vendor::where('name', 'VEX Robotics')->first();
        $mcMaster = Vendor::where('name', 'McMaster-Carr')->first();

        // ========================================
        // Vendor Contacts
        // ========================================

        // REV Robotics contacts
        VendorContact::create([
            'location_id' => $supplier->id,
            'vendor_id' => $revRobotics->id,
            'contact_name' => 'Sarah Johnson',
            'contact_role' => 'Sales Representative',
            'contact_email' => 'sarah.johnson@revrobotics.com',
            'contact_phone' => '555-0201',
            'notes' => 'Primary contact for bulk orders. Available Mon-Fri 9am-5pm EST.',
        ]);

        VendorContact::create([
            'location_id' => $teamAlpha->id,
            'vendor_id' => $revRobotics->id,
            'contact_name' => 'Mike Chen',
            'contact_role' => 'Technical Support',
            'contact_email' => 'mike.chen@revrobotics.com',
            'contact_phone' => '555-0202',
            'notes' => 'Helped us troubleshoot SPARK MAX issues. Very responsive.',
        ]);

        // AndyMark contacts
        VendorContact::create([
            'location_id' => $supplier->id,
            'vendor_id' => $andyMark->id,
            'contact_name' => 'Jennifer Martinez',
            'contact_role' => 'Account Manager',
            'contact_email' => 'j.martinez@andymark.com',
            'contact_phone' => '555-0203',
            'notes' => 'Handles our account. Can expedite orders if needed.',
        ]);

        VendorContact::create([
            'location_id' => $teamBeta->id,
            'vendor_id' => $andyMark->id,
            'contact_name' => 'David Park',
            'contact_role' => 'Sales Representative',
            'contact_email' => 'david.park@andymark.com',
            'contact_phone' => null,
            'notes' => 'Prefers email communication. Usually responds within 24 hours.',
        ]);

        // West Coast Products contacts
        VendorContact::create([
            'location_id' => $supplier->id,
            'vendor_id' => $wcProducts->id,
            'contact_name' => 'Alex Thompson',
            'contact_role' => 'Sales Manager',
            'contact_email' => 'alex@wcproducts.com',
            'contact_phone' => '555-0204',
            'notes' => 'Great for custom orders and special requests.',
        ]);

        VendorContact::create([
            'location_id' => $teamAlpha->id,
            'vendor_id' => $wcProducts->id,
            'contact_name' => 'Rachel Kim',
            'contact_role' => 'Customer Service',
            'contact_email' => null,
            'contact_phone' => '555-0205',
            'notes' => 'Phone support only. Best to call in the morning.',
        ]);

        // VEX Robotics contact
        VendorContact::create([
            'location_id' => $supplier->id,
            'vendor_id' => $vexRobotics->id,
            'contact_name' => 'Tom Wilson',
            'contact_role' => 'Regional Sales Manager',
            'contact_email' => 'tom.wilson@vexrobotics.com',
            'contact_phone' => '555-0206',
            'notes' => 'Covers our region. Offers volume discounts for large orders.',
        ]);

        // McMaster-Carr contact
        VendorContact::create([
            'location_id' => $supplier->id,
            'vendor_id' => $mcMaster->id,
            'contact_name' => 'Customer Service Team',
            'contact_role' => 'General Support',
            'contact_email' => 'support@mcmaster.com',
            'contact_phone' => '555-0207',
            'notes' => 'No dedicated rep. Use general customer service line.',
        ]);

        // ========================================
        // Location Vendor Notes
        // ========================================

        // Central Supply notes
        LocationVendorNote::create([
            'location_id' => $supplier->id,
            'vendor_id' => $revRobotics->id,
            'notes' => 'Preferred vendor for motors and controllers. Excellent warranty support. Net 30 payment terms.',
        ]);

        LocationVendorNote::create([
            'location_id' => $supplier->id,
            'vendor_id' => $andyMark->id,
            'notes' => 'Good for structural components and wheels. Sometimes has stock issues during build season. Net 30 terms.',
        ]);

        LocationVendorNote::create([
            'location_id' => $supplier->id,
            'vendor_id' => $wcProducts->id,
            'notes' => 'Best prices on gearboxes and custom machined parts. Lead time can be 2-3 weeks for custom orders.',
        ]);

        LocationVendorNote::create([
            'location_id' => $supplier->id,
            'vendor_id' => $mcMaster->id,
            'notes' => 'Go-to for fasteners and hardware. Fast shipping but no discounts. Use for emergency orders only.',
        ]);

        // Team Alpha notes
        LocationVendorNote::create([
            'location_id' => $teamAlpha->id,
            'vendor_id' => $revRobotics->id,
            'notes' => 'Great technical support. Mike Chen helped us debug motor controller issues last season.',
        ]);

        LocationVendorNote::create([
            'location_id' => $teamAlpha->id,
            'vendor_id' => $andyMark->id,
            'notes' => 'Reliable but shipping can be slow. Order early during build season.',
        ]);

        // Team Beta notes
        LocationVendorNote::create([
            'location_id' => $teamBeta->id,
            'vendor_id' => $andyMark->id,
            'notes' => 'David Park is very helpful. Always check for promo codes before ordering.',
        ]);

        LocationVendorNote::create([
            'location_id' => $teamBeta->id,
            'vendor_id' => $vexRobotics->id,
            'notes' => 'Good selection of gears and sprockets. Prices are competitive.',
        ]);
    }
}

