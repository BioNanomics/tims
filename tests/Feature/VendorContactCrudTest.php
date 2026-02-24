<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VendorContactCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_vendor_contact_with_valid_data(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.contacts.store', [$location, $vendor]),
            [
                'contact_name' => 'Jane Smith',
                'contact_email' => 'jane@vendor.com',
                'contact_phone' => '555-123-4567',
                'contact_role' => 'Sales Rep',
                'notes' => 'Primary contact for orders',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Jane Smith',
            'contact_email' => 'jane@vendor.com',
            'contact_phone' => '555-123-4567',
            'contact_role' => 'Sales Rep',
            'notes' => 'Primary contact for orders',
        ]);
    }

    public function test_update_contact_ownership_verified(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Old Name',
            'contact_email' => 'old@vendor.com',
        ]);

        $response = $this->actingAs($user)->put(
            route('locations.vendors.contacts.update', [$location, $vendor, $contact]),
            [
                'contact_name' => 'Updated Name',
                'contact_email' => 'updated@vendor.com',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'id' => $contact->id,
            'contact_name' => 'Updated Name',
            'contact_email' => 'updated@vendor.com',
        ]);
    }

    public function test_delete_contact_ownership_verified(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'To Delete',
            'contact_email' => 'delete@vendor.com',
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.vendors.contacts.destroy', [$location, $vendor, $contact])
        );

        $response->assertRedirect();

        $this->assertDatabaseMissing('vendor_contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_cross_location_contact_update_blocked(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Shared Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        // Contact belongs to location1
        $contact = VendorContact::create([
            'location_id' => $location1->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Location1 Contact',
            'contact_email' => 'loc1@vendor.com',
        ]);

        // Try to update via location2 -- should be blocked (404)
        $response = $this->actingAs($user)->put(
            route('locations.vendors.contacts.update', [$location2, $vendor, $contact]),
            [
                'contact_name' => 'Hijacked Name',
                'contact_email' => 'hijacked@vendor.com',
            ]
        );

        $response->assertNotFound();

        // Original contact should be unchanged
        $this->assertDatabaseHas('vendor_contacts', [
            'id' => $contact->id,
            'contact_name' => 'Location1 Contact',
            'contact_email' => 'loc1@vendor.com',
        ]);
    }

    public function test_cross_location_contact_delete_blocked(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');
        $location2->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Shared Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        // Contact belongs to location1
        $contact = VendorContact::create([
            'location_id' => $location1->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Location1 Contact',
            'contact_email' => 'loc1@vendor.com',
        ]);

        // Try to delete via location2 -- should be blocked (404)
        $response = $this->actingAs($user)->delete(
            route('locations.vendors.contacts.destroy', [$location2, $vendor, $contact])
        );

        $response->assertNotFound();

        // Contact should still exist
        $this->assertDatabaseHas('vendor_contacts', [
            'id' => $contact->id,
        ]);
    }
}
