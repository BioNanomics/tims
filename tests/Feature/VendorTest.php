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

    public function test_admin_can_create_global_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'website' => 'https://globalvendor.com',
            'is_global' => true,
        ]);

        $response->assertRedirect(route('vendors.index'));

        $this->assertDatabaseHas('vendors', [
            'name' => 'Global Vendor Inc',
            'is_global' => true,
            'location_id' => null,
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

    public function test_member_cannot_create_global_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('vendors.store'), [
            'name' => 'Global Vendor Inc',
            'is_global' => true,
        ]);

        $response->assertSessionHasErrors('is_global');
    }

    public function test_admin_can_update_vendor(): void
    {
        $user = User::factory()->create();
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

        $response->assertRedirect(route('vendors.index'));

        $this->assertDatabaseHas('vendors', [
            'id' => $vendor->id,
            'name' => 'Updated Vendor Name',
            'website' => 'https://updated.com',
        ]);
    }

    public function test_admin_can_delete_vendor(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => true,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->delete(route('vendors.destroy', $vendor));

        $response->assertRedirect(route('vendors.index'));

        $this->assertDatabaseMissing('vendors', [
            'id' => $vendor->id,
        ]);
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
}
