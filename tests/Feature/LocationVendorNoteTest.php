<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationVendorNote;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationVendorNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_new_vendor_note(): void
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
                'notes' => 'Great vendor for bulk orders.',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Great vendor for bulk orders.',
        ]);
    }

    public function test_update_existing_vendor_note_upsert(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Original note',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'Updated note via upsert',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_vendor_notes', [
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Updated note via upsert',
        ]);

        // Should only have one note (updateOrCreate behavior)
        $this->assertEquals(1, LocationVendorNote::where('location_id', $location->id)
            ->where('vendor_id', $vendor->id)
            ->count());
    }

    public function test_delete_vendor_note(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $vendor = Vendor::create([
            'name' => 'Test Vendor',
            'is_global' => false,
            'created_by_user_id' => $user->id,
        ]);

        LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Note to delete',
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

    public function test_member_cannot_create_vendor_note(): void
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
            route('locations.vendors.notes.store', [$location, $vendor]),
            [
                'notes' => 'Should not be allowed',
            ]
        );

        $response->assertForbidden();

        $this->assertDatabaseMissing('location_vendor_notes', [
            'vendor_id' => $vendor->id,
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
            'created_by_user_id' => $user->id,
        ]);

        $note = LocationVendorNote::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'notes' => 'Protected note',
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.vendors.notes.destroy', [$location, $vendor])
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('location_vendor_notes', ['id' => $note->id]);
    }
}
