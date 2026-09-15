<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorRelationship;
use App\Notifications\GlobalVendorRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class VendorTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_admin_can_create_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'website' => 'https://globalvendor.com',
            'is_global' => true,
        ]);

        $response->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('vendors', [
            'name' => 'Global Vendor Inc',
            'is_global' => true,
            'location_id' => null,
        ]);
    }

    public function test_location_admin_requesting_global_creates_local_with_pending_approval(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'website' => 'https://globalvendor.com',
            'is_global' => true,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));

        // Vendor is created as local with pending approval
        $this->assertDatabaseHas('vendors', [
            'name' => 'Global Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
        ]);
    }

    public function test_admin_can_create_local_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Local Vendor LLC',
            'website' => 'https://localvendor.com',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));

        $this->assertDatabaseHas('vendors', [
            'name' => 'Local Vendor LLC',
            'is_global' => false,
            'location_id' => $location->id,
        ]);
    }

    public function test_member_cannot_create_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Members cannot create vendors
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertForbidden();

        // Vendor should not be created
        $this->assertDatabaseMissing('vendors', [
            'name' => 'Test Vendor Inc',
        ]);
    }

    public function test_system_admin_can_update_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->patch(route('vendors.update', $vendor), [
            'name' => 'Updated Vendor Name',
            'website' => 'https://updated.com',
        ]);

        $response->assertRedirect(route('vendors.show', $vendor));

        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'name' => 'Updated Vendor Name',
            'website' => 'https://updated.com',
        ]);
    }

    public function test_location_admin_cannot_update_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->patch(route('vendors.update', $vendor), [
            'name' => 'Updated Vendor Name',
            'website' => 'https://updated.com',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'name' => 'Test Vendor',
        ]);
    }

    public function test_system_admin_can_promote_local_vendor_to_global_via_update(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $vendor = Vendor::create([
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->patch(route('vendors.update', $vendor), [
            'name' => 'Local Vendor Inc',
            'is_global' => true,
        ]);

        $response->assertRedirect(route('vendors.show', $vendor));
        $response->assertSessionHas('success', 'Vendor updated successfully.');

        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'is_global' => true,
            'location_id' => null,
        ]);
    }

    public function test_location_admin_promoting_vendor_via_update_creates_pending_approval(): void
    {
        Notification::fake();

        $systemAdmin = User::factory()->create(['is_admin' => true]);
        $locationAdmin = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($locationAdmin, 'admin');

        $vendor = Vendor::create([
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $locationAdmin->id,
        ]);

        $response = $this->actingAs($locationAdmin)->patch(route('vendors.update', $vendor), [
            'name' => 'Local Vendor Inc',
            'is_global' => true,
        ]);

        $response->assertRedirect(route('vendors.show', $vendor));
        $response->assertSessionHas('success', 'Vendor updated. Your request for global vendor status has been submitted for review.');

        // Vendor stays local until an admin approves the request
        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
        ]);
        $this->assertNotNull($vendor->fresh()->global_approval_requested_at);

        // System admin should be notified
        Notification::assertSentTo($systemAdmin, GlobalVendorRequestNotification::class);
    }

    public function test_cannot_promote_vendor_to_global_via_update_with_duplicate_name(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $existingGlobalVendor = Vendor::create([
            'name' => 'Acme Corporation',
            'is_global' => true,
            'created_by_user_id' => $admin->id,
        ]);

        $vendor = Vendor::create([
            'name' => 'Acme Corporation',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->patch(route('vendors.update', $vendor), [
            'name' => 'Acme Corporation',
            'is_global' => true,
        ]);

        $response->assertSessionHasErrors('name');

        // Vendor is unchanged
        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'is_global' => false,
            'location_id' => $location->id,
        ]);
        $this->assertEquals(1, Vendor::global()->where('name', 'Acme Corporation')->count());
        $this->assertEquals($existingGlobalVendor->id, Vendor::global()->where('name', 'Acme Corporation')->first()->id);
    }

    public function test_system_admin_can_delete_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->delete(route('vendors.destroy', $vendor));

        $response->assertRedirect(route('dashboard'));

        $this->assertDatabaseMissing('vendors', [
            'id' => $vendor->id,
        ]);
    }

    public function test_location_admin_cannot_delete_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->delete(route('vendors.destroy', $vendor));

        $response->assertForbidden();

        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
        ]);
    }

    public function test_non_admin_cannot_edit_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('vendors.edit', $vendor));
        $response->assertForbidden();

        $response = $this->actingAs($user)->patch(route('vendors.update', $vendor), [
            'name' => 'Updated Vendor Name',
        ]);
        $response->assertForbidden();

        $response = $this->actingAs($user)->delete(route('vendors.destroy', $vendor));
        $response->assertForbidden();
    }

    public function test_system_admin_can_see_edit_button_for_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', $vendor));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.edit', true)
        );
    }

    public function test_location_admin_cannot_see_edit_button_for_global_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', $vendor));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.edit', false)
        );
    }

    public function test_location_admin_can_see_edit_button_for_local_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('vendors.show', $vendor));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Show')
            ->where('can.edit', true)
        );
    }

    // Test removed: vendor_relationships table was dropped in vendor management refactor
    // Vendor relationships were replaced with location-specific vendor notes and contacts
    // See migration: 2025_12_18_000005_drop_vendor_relationships_table.php

    public function test_cannot_create_vendor_with_duplicate_global_vendor_name(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create an existing global vendor
        $existingVendor = Vendor::create([
            'name' => 'Acme Corporation',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create a new vendor with the same name
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Acme Corporation',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingVendor->id);

        // Verify the error message mentions the existing vendor
        $errors = session('errors');
        $this->assertStringContainsString('Acme Corporation', $errors->get('name')[0]);
        $this->assertStringContainsString('already exists', $errors->get('name')[0]);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_cannot_create_vendor_with_duplicate_global_vendor_name_case_insensitive(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create an existing global vendor
        $existingVendor = Vendor::create([
            'name' => 'Acme Corporation',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create a new vendor with the same name but different case
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'ACME CORPORATION',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingVendor->id);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_can_create_local_vendor_with_same_name_at_different_location(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'inventory_manager');
        $location2->addUser($user, 'inventory_manager');

        // Create a local vendor at location 1
        $existingVendor = Vendor::create([
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location1->id,
            'created_by_user_id' => $user->id,
        ]);

        // Should be able to create a vendor with the same name at location 2
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location2->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location2));

        // Verify two vendors exist with the same name
        $this->assertEquals(2, Vendor::where('name', 'Local Vendor Inc')->count());
    }

    public function test_cannot_create_local_vendor_with_same_name_at_same_location(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create a local vendor at the location
        $existingVendor = Vendor::create([
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create another vendor with the same name at the same location
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingVendor->id);

        // Verify the error message mentions the location
        $errors = session('errors');
        $this->assertStringContainsString('Local Vendor Inc', $errors->get('name')[0]);
        $this->assertStringContainsString('already exists at this location', $errors->get('name')[0]);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_cannot_create_local_vendor_with_same_name_at_same_location_case_insensitive(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create a local vendor at the location
        $existingVendor = Vendor::create([
            'name' => 'Local Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create another vendor with the same name (different case) at the same location
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'LOCAL VENDOR INC',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingVendor->id);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_cannot_create_local_vendor_when_global_vendor_exists_with_same_name(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create a global vendor
        $existingGlobalVendor = Vendor::create([
            'name' => 'Global Vendor Inc',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create a local vendor with the same name
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingGlobalVendor->id);

        // Verify the error message mentions global vendor
        $errors = session('errors');
        $this->assertStringContainsString('Global Vendor Inc', $errors->get('name')[0]);
        $this->assertStringContainsString('global vendor', $errors->get('name')[0]);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_system_admin_cannot_create_global_vendor_with_duplicate_name(): void
    {
        $user = User::factory()->create(['is_admin' => true]);

        // Create an existing global vendor
        $existingVendor = Vendor::create([
            'name' => 'Global Vendor Inc',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        // Attempt to create another global vendor with the same name
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'is_global' => true,
        ]);

        $response->assertSessionHasErrors('name');
        $response->assertSessionHas('existing_vendor_id', $existingVendor->id);

        // Verify no new vendor was created
        $this->assertEquals(1, Vendor::count());
    }

    public function test_admin_can_create_vendor_contact(): void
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
                'contact_name' => 'John Doe',
                'contact_role' => 'Sales Rep',
                'contact_email' => 'john@vendor.com',
                'contact_phone' => '555-123-4567',
                'notes' => 'Primary contact',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'John Doe',
            'contact_email' => 'john@vendor.com',
        ]);
    }

    public function test_vendor_contact_requires_email_or_phone(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        // Try to create contact without email or phone
        $response = $this->actingAs($user)->post(
            route('locations.vendors.contacts.store', [$location, $vendor]),
            [
                'contact_name' => 'John Doe',
                'contact_role' => 'Sales Rep',
            ]
        );

        $response->assertSessionHasErrors(['contact_email', 'contact_phone']);
    }

    public function test_vendor_contact_accepts_email_only(): void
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
                'contact_name' => 'Jane Doe',
                'contact_email' => 'jane@vendor.com',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Jane Doe',
            'contact_email' => 'jane@vendor.com',
        ]);
    }

    public function test_vendor_contact_accepts_phone_only(): void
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
                'contact_name' => 'Bob Smith',
                'contact_phone' => '555-987-6543',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Bob Smith',
            'contact_phone' => '555-987-6543',
        ]);
    }

    public function test_admin_can_update_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = \App\Models\VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'contact_name' => 'Old Name',
            'contact_email' => 'old@vendor.com',
        ]);

        $response = $this->actingAs($user)->put(
            route('locations.vendors.contacts.update', [$location, $vendor, $contact]),
            [
                'contact_name' => 'New Name',
                'contact_email' => 'new@vendor.com',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('vendor_contacts', [
            'id' => $contact->id,
            'contact_name' => 'New Name',
            'contact_email' => 'new@vendor.com',
        ]);
    }

    public function test_admin_can_delete_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $contact = \App\Models\VendorContact::create([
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

    public function test_admin_can_create_location_vendor_note(): void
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
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'This vendor offers great discounts on bulk orders.',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'This vendor offers great discounts on bulk orders.',
        ]);
    }

    public function test_admin_can_update_location_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        \App\Models\LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Old note',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'Updated note',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Updated note',
        ]);

        // Should only have one note (updateOrCreate)
        $this->assertEquals(1, \App\Models\LocationVendorNote::where('location_id', $location->id)
            ->where('vendor_id', $vendor->id)
            ->count());
    }

    public function test_admin_can_delete_location_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        \App\Models\LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'To delete',
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.vendors.notes.destroy', [$location, $vendor])
        );

        $response->assertRedirect();

        $this->assertDatabaseMissing('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
        ]);
    }

    public function test_member_cannot_create_vendor_contact(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.contacts.store', [$location, $vendor]),
            [
                'contact_name' => 'John Doe',
                'contact_email' => 'john@vendor.com',
            ]
        );

        $response->assertForbidden();
    }

    public function test_index_redirects_to_dashboard(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('vendors.index'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('info');
    }

    public function test_for_location_lists_vendors_scoped_to_location(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Create a global vendor
        $globalVendor = Vendor::create([
            'name' => 'Global Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        // Create a local vendor for this location
        $localVendor = Vendor::create([
            'name' => 'Local Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create a local vendor for a different location (should NOT appear)
        $otherLocation = Location::factory()->create();
        Vendor::create([
            'name' => 'Other Location Vendor',
            'is_global' => false,
            'location_id' => $otherLocation->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('locations.vendors.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Vendors/Index')
            ->has('vendors', 2)
            ->where('location.id', $location->id)
        );
    }

    public function test_for_location_requires_location_membership(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        // User is NOT a member of the location

        $response = $this->actingAs($user)->get(route('locations.vendors.index', $location));

        $response->assertForbidden();
    }

    public function test_create_renders_vendor_creation_form(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('vendors.create'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Create')
            ->where('location', null)
        );
    }

    public function test_create_with_location_context(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->get(route('vendors.create', ['location_id' => $location->id]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Vendors/Create')
            ->where('location.id', $location->id)
        );
    }

    public function test_create_with_location_context_requires_authorization(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->get(route('vendors.create', ['location_id' => $location->id]));

        $response->assertForbidden();
    }
}
