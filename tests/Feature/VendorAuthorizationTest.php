<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VendorAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_cannot_create_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('vendors', ['name' => 'Test Vendor']);
    }

    public function test_inventory_manager_can_create_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));
        $this->assertDatabaseHas('vendors', [
            'name' => 'Test Vendor',
            'location_id' => $location->id,
        ]);
    }

    public function test_admin_can_create_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));
        $this->assertDatabaseHas('vendors', [
            'name' => 'Test Vendor',
            'location_id' => $location->id,
        ]);
    }



    public function test_global_admin_can_create_vendor_at_any_location(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertRedirect(route('locations.vendors.index', $location));
        $this->assertDatabaseHas('vendors', [
            'name' => 'Test Vendor',
            'location_id' => $location->id,
        ]);
    }

    public function test_member_cannot_edit_vendor(): void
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

        $response = $this->actingAs($user)->get(route('vendors.edit', $vendor));
        $response->assertForbidden();

        $response = $this->actingAs($user)->patch(route('vendors.update', $vendor), [
            'name' => 'Updated Vendor',
        ]);
        $response->assertForbidden();
    }

    public function test_inventory_manager_can_edit_vendor(): void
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

        $response = $this->actingAs($user)->get(route('vendors.edit', $vendor));
        $response->assertOk();

        $response = $this->actingAs($user)->patch(route('vendors.update', $vendor), [
            'name' => 'Updated Vendor',
        ]);
        $response->assertRedirect();
        $this->assertDatabaseHas('vendors', ['name' => 'Updated Vendor']);
    }

    public function test_suspended_user_cannot_create_vendor(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Suspend the user
        $location->suspendUser($user, $admin);

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('vendors', ['name' => 'Test Vendor']);
    }

    public function test_non_member_cannot_create_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is not a member of the location

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Test Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('vendors', ['name' => 'Test Vendor']);
    }

    public function test_vendor_index_page_shows_create_button_for_inventory_manager(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->get(route('locations.vendors.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Vendors/Index')
            ->where('canCreateVendor', true)
        );
    }

    public function test_vendor_index_page_hides_create_button_for_member(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->get(route('locations.vendors.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Vendors/Index')
            ->where('canCreateVendor', false)
        );
    }
}
