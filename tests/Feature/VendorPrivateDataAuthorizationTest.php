<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationVendorNote;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VendorPrivateDataAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_cannot_view_vendor_private_data(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create private data
        LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);

        VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', [
            'vendor' => $vendor->id,
            'location_id' => $location->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.viewPrivateData', false)
            ->where('locationNote', null)
            ->where('locationContacts', [])
        );
    }

    public function test_inventory_manager_can_view_vendor_private_data(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create private data
        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', [
            'vendor' => $vendor->id,
            'location_id' => $location->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.viewPrivateData', true)
            ->where('locationNote.id', $note->id)
            ->has('locationContacts', 1)
            ->where('locationContacts.0.id', $contact->id)
        );
    }

    public function test_admin_can_view_vendor_private_data(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create private data
        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', [
            'vendor' => $vendor->id,
            'location_id' => $location->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.viewPrivateData', true)
            ->where('locationNote.id', $note->id)
            ->has('locationContacts', 1)
            ->where('locationContacts.0.id', $contact->id)
        );
    }

    public function test_global_admin_can_view_vendor_private_data_at_any_location(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();
        // Global admin is NOT a member of this location

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create private data
        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', [
            'vendor' => $vendor->id,
            'location_id' => $location->id,
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.viewPrivateData', true)
            ->where('locationNote.id', $note->id)
            ->has('locationContacts', 1)
            ->where('locationContacts.0.id', $contact->id)
        );
    }

    public function test_member_cannot_create_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.contacts.store', [$location, $vendor]),
            [
                'contact_name' => 'John Doe',
                'contact_email' => 'john@example.com',
            ]
        );

        $response->assertForbidden();
        $this->assertDatabaseMissing('vendor_contacts', [
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
        ]);
    }

    public function test_inventory_manager_can_create_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.contacts.store', [$location, $vendor]),
            [
                'contact_name' => 'John Doe',
                'contact_email' => 'john@example.com',
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('vendor_contacts', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);
    }

    public function test_member_cannot_update_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->put(
            route('locations.vendors.contacts.update', [$location, $vendor, $contact]),
            [
                'contact_name' => 'Jane Doe',
                'contact_email' => 'jane@example.com',
            ]
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('vendor_contacts', [
            'id' => $contact->id,
            'contact_name' => 'John Doe',
        ]);
    }

    public function test_member_cannot_delete_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@example.com',
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.vendors.contacts.destroy', [$location, $vendor, $contact])
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('vendor_contacts', ['id' => $contact->id]);
    }

    public function test_member_cannot_create_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'Private notes about this vendor',
            ]
        );

        $response->assertForbidden();
        $this->assertDatabaseMissing('location_vendor_notes', [
            'vendor_id' => $vendor->id,
        ]);
    }

    public function test_inventory_manager_can_create_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'Private notes about this vendor',
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);
    }

    public function test_member_cannot_delete_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Private notes about this vendor',
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.vendors.notes.destroy', [$location, $vendor])
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('location_vendor_notes', ['id' => $note->id]);
    }
}
