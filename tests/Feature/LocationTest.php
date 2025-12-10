<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_location(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/locations', [
            'name' => 'Test Location',
            'description' => 'Test Description',
            'contact_email' => 'test@example.com',
            'contact_phone' => '123-456-7890',
            'charge_for_transfers' => true,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('locations', [
            'name' => 'Test Location',
            'description' => 'Test Description',
        ]);

        $location = Location::where('name', 'Test Location')->first();
        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('owner', $location->getUserRole($user));
    }

    public function test_user_can_view_their_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'owner');

        $response = $this->actingAs($user)->get('/locations');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Index')
            ->has('locations', 1)
        );
    }

    public function test_user_can_update_location_as_admin(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create(['name' => 'Old Name']);
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->put("/locations/{$location->id}", [
            'name' => 'New Name',
            'description' => 'Updated Description',
            'contact_email' => 'new@example.com',
            'contact_phone' => '987-654-3210',
            'charge_for_transfers' => false,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'name' => 'New Name',
            'description' => 'Updated Description',
        ]);
    }

    public function test_member_cannot_update_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create(['name' => 'Test Location']);
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->put("/locations/{$location->id}", [
            'name' => 'New Name',
        ]);

        $response->assertForbidden();
    }

    public function test_only_owner_can_delete_location(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');
        $location->addUser($admin, 'admin');

        // Admin cannot delete
        $response = $this->actingAs($admin)->delete("/locations/{$location->id}");
        $response->assertForbidden();

        // Owner can delete
        $response = $this->actingAs($owner)->delete("/locations/{$location->id}");
        $response->assertRedirect();
        $this->assertSoftDeleted('locations', ['id' => $location->id]);
    }

    public function test_user_can_add_member_to_location(): void
    {
        $owner = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'member@example.com']);
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');

        $response = $this->actingAs($owner)->post("/locations/{$location->id}/users", [
            'email' => 'member@example.com',
            'role' => 'member',
        ]);

        $response->assertRedirect();
        $this->assertTrue($location->hasUser($newMember));
        $this->assertEquals('member', $location->getUserRole($newMember));
    }

    public function test_user_can_request_access_to_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $response = $this->actingAs($user)->post("/locations/{$location->id}/access-requests", [
            'message' => 'Please let me join',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('access_requests', [
            'user_id' => $user->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);
    }

    public function test_global_admin_can_view_all_locations(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $regularUser = User::factory()->create();

        // Create locations that the global admin is NOT a member of
        $location1 = Location::factory()->create(['name' => 'Location 1']);
        $location2 = Location::factory()->create(['name' => 'Location 2']);
        $location1->addUser($regularUser, 'owner');
        $location2->addUser($regularUser, 'owner');

        // Global admin should see all locations
        $response = $this->actingAs($globalAdmin)->get('/locations');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Index')
            ->has('locations', 2)
            ->where('isGlobalAdmin', true)
        );
    }

    public function test_global_admin_can_view_any_location(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $regularUser = User::factory()->create();

        // Create a location that the global admin is NOT a member of
        $location = Location::factory()->create(['name' => 'Test Location']);
        $location->addUser($regularUser, 'owner');

        // Global admin should be able to view the location
        $response = $this->actingAs($globalAdmin)->get("/locations/{$location->id}");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('isGlobalAdmin', true)
            ->where('userRole', 'system_admin')
        );
    }

    public function test_global_admin_can_adjust_location_balance(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create(['balance' => 100.00]);

        // Credit balance
        $response = $this->actingAs($globalAdmin)->post("/locations/{$location->id}/adjust-balance", [
            'amount' => 50.00,
            'reason' => 'Initial funding',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'balance' => 150.00,
        ]);

        // Debit balance
        $response = $this->actingAs($globalAdmin)->post("/locations/{$location->id}/adjust-balance", [
            'amount' => -25.00,
            'reason' => 'Correction',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'balance' => 125.00,
        ]);
    }

    public function test_regular_user_cannot_adjust_location_balance(): void
    {
        $owner = User::factory()->create();
        $location = Location::factory()->create(['balance' => 100.00]);
        $location->addUser($owner, 'owner');

        // Even the owner cannot adjust balance
        $response = $this->actingAs($owner)->post("/locations/{$location->id}/adjust-balance", [
            'amount' => 50.00,
            'reason' => 'Attempted adjustment',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('locations', [
            'id' => $location->id,
            'balance' => 100.00, // unchanged
        ]);
    }
}
