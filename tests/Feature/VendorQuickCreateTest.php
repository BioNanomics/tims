<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VendorQuickCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_manager_can_create_local_vendor_via_quick_endpoint(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Quick Vendor Inc',
                'website' => 'https://quickvendor.com',
                'customer_service_email' => 'support@quickvendor.com',
                'customer_service_phone' => '555-123-4567',
                'is_global' => false,
            ]
        );

        $response->assertStatus(201);
        $response->assertJson([
            'vendor' => [
                'name' => 'Quick Vendor Inc',
                'is_global' => false,
                'website' => 'https://quickvendor.com',
                'customer_service_email' => 'support@quickvendor.com',
                'customer_service_phone' => '555-123-4567',
            ],
        ]);

        $this->assertDatabaseHas('vendors', [
            'name' => 'Quick Vendor Inc',
            'is_global' => false,
            'location_id' => $location->id,
        ]);
    }

    public function test_system_admin_can_create_global_vendor_via_quick_endpoint(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Global Quick Vendor',
                'is_global' => true,
            ]
        );

        $response->assertStatus(201);
        $response->assertJson([
            'vendor' => [
                'name' => 'Global Quick Vendor',
                'is_global' => true,
            ],
        ]);

        $this->assertDatabaseHas('vendors', [
            'name' => 'Global Quick Vendor',
            'is_global' => true,
            'location_id' => null,
        ]);
    }

    public function test_inventory_manager_can_request_global_status_via_quick_endpoint(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Requested Global Vendor',
                'is_global' => true,
            ]
        );

        $response->assertStatus(201);
        $response->assertJson([
            'vendor' => [
                'name' => 'Requested Global Vendor',
                'is_global' => false, // Created as local until approved
            ],
        ]);

        $this->assertDatabaseHas('vendors', [
            'name' => 'Requested Global Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'global_approval_status' => 'pending',
        ]);
    }

    public function test_quick_endpoint_returns_validation_error_for_missing_name(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'is_global' => false,
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
    }

    public function test_quick_endpoint_returns_error_for_duplicate_local_vendor(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create existing local vendor
        Vendor::create([
            'name' => 'Existing Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Existing Vendor',
                'is_global' => false,
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
    }

    public function test_quick_endpoint_returns_error_for_duplicate_local_vendor_case_insensitive(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create existing local vendor
        Vendor::create([
            'name' => 'Existing Vendor',
            'is_global' => false,
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'EXISTING VENDOR', // Different case
                'is_global' => false,
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
    }

    public function test_quick_endpoint_returns_error_when_global_vendor_exists(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        // Create existing global vendor
        Vendor::create([
            'name' => 'Global Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Global Vendor',
                'is_global' => false,
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
    }

    public function test_unauthorized_user_cannot_create_vendor_via_quick_endpoint(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        // User is NOT a member of the location

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Unauthorized Vendor',
                'is_global' => false,
            ]
        );

        $response->assertForbidden();
    }

    public function test_quick_endpoint_accepts_only_name_as_minimum(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Minimal Vendor',
            ]
        );

        $response->assertStatus(201);
        $response->assertJson([
            'vendor' => [
                'name' => 'Minimal Vendor',
                'is_global' => false,
            ],
        ]);

        $this->assertDatabaseHas('vendors', [
            'name' => 'Minimal Vendor',
            'is_global' => false,
            'location_id' => $location->id,
        ]);
    }

    public function test_member_cannot_create_vendor_via_quick_endpoint(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->postJson(
            route('locations.vendors.store-quick', $location),
            [
                'name' => 'Test Vendor',
            ]
        );

        $response->assertForbidden();

        $this->assertDatabaseMissing('vendors', [
            'name' => 'Test Vendor',
        ]);
    }
}

