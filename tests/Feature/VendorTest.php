<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorRelationship;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_member_can_create_vendor_and_request_global_status(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // Members can now create vendors and request global status
        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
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

    public function test_admin_can_create_vendor_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('locations.vendor-relationships.store', $location), [
            'vendor_id' => $vendor->id,
            'account_number' => 'ACC123',
            'discount_rate' => 15.5,
            'payment_terms' => 'Net 30',
        ]);

        $response->assertRedirect(route('locations.vendor-relationships.index', $location));

        $this->assertDatabaseHas('vendor_relationships', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'account_number' => 'ACC123',
        ]);
    }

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
        $location1->addUser($user, 'member');
        $location2->addUser($user, 'member');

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
        $location->addUser($user, 'member');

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
        $location->addUser($user, 'member');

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
}
