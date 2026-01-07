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
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('locations', [
            'name' => 'Test Location',
            'description' => 'Test Description',
        ]);

        $location = Location::where('name', 'Test Location')->first();
        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('admin', $location->getUserRole($user));
    }

    public function test_user_can_view_their_locations(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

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

    public function test_only_admin_can_delete_location(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        // Member cannot delete
        $response = $this->actingAs($member)->delete("/locations/{$location->id}");
        $response->assertForbidden();

        // Admin can delete
        $response = $this->actingAs($admin)->delete("/locations/{$location->id}");
        $response->assertRedirect();
        $this->assertSoftDeleted('locations', ['id' => $location->id]);
    }

    public function test_user_can_add_member_to_location(): void
    {
        $admin = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'member@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users", [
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
        $location1->addUser($regularUser, 'admin');
        $location2->addUser($regularUser, 'admin');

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
        $location->addUser($regularUser, 'admin');

        // Global admin should be able to view the location
        $response = $this->actingAs($globalAdmin)->get("/locations/{$location->id}");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Show')
            ->where('isGlobalAdmin', true)
            ->where('userRole', 'system_admin')
        );
    }

    public function test_admin_can_create_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.storage-locations.store', $location), [
            'name' => 'Warehouse A',
            'sort_order' => 1,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('storage_locations', [
            'location_id' => $location->id,
            'name' => 'Warehouse A',
            'parent_id' => null,
            'depth' => 0,
        ]);
    }

    public function test_admin_can_create_nested_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $parent = $location->storageLocations()->create([
            'name' => 'Warehouse A',
            'depth' => 0,
        ]);

        $response = $this->actingAs($user)->post(route('locations.storage-locations.store', $location), [
            'name' => 'Shelf 1',
            'parent_id' => $parent->id,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('storage_locations', [
            'location_id' => $location->id,
            'name' => 'Shelf 1',
            'parent_id' => $parent->id,
            'depth' => 1,
        ]);
    }

    public function test_admin_can_update_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storageLocation = $location->storageLocations()->create([
            'name' => 'Old Name',
            'depth' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.storage-locations.update', [$location, $storageLocation]),
            ['name' => 'New Name']
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('storage_locations', [
            'id' => $storageLocation->id,
            'name' => 'New Name',
        ]);
    }

    public function test_admin_can_delete_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $storageLocation = $location->storageLocations()->create([
            'name' => 'To Delete',
            'depth' => 0,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.storage-locations.destroy', [$location, $storageLocation])
        );

        $response->assertRedirect();

        $this->assertDatabaseMissing('storage_locations', [
            'id' => $storageLocation->id,
        ]);
    }

    public function test_member_cannot_create_storage_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.storage-locations.store', $location), [
            'name' => 'Warehouse A',
        ]);

        $response->assertForbidden();
    }

    public function test_admin_can_create_join_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.join-links.store', $location), [
            'expires_in_days' => 7,
            'max_uses' => 10,
            'default_role' => 'member',
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('location_join_tokens', [
            'location_id' => $location->id,
            'default_role' => 'member',
            'max_uses' => 10,
            'is_active' => true,
        ]);
    }

    public function test_admin_can_revoke_join_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = \App\Models\LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => \App\Models\LocationJoinToken::generateToken(),
            'created_by_user_id' => $user->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.join-links.destroy', [$location, $token->id])
        );

        $response->assertRedirect();

        $token->refresh();
        $this->assertFalse($token->is_active);
    }

    public function test_admin_can_send_member_invitation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.invitations.store', $location),
            [
                'email' => 'newmember@example.com',
                'role' => 'member',
                'custom_message' => 'Welcome to our team!',
            ]
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'newmember@example.com',
            'type' => 'email_invitation',
            'role' => 'member',
            'status' => 'pending',
        ]);
    }

    public function test_cannot_invite_existing_member(): void
    {
        $admin = User::factory()->create();
        $existingMember = User::factory()->create(['email' => 'existing@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($existingMember, 'member');

        $response = $this->actingAs($admin)->post(
            route('locations.invitations.store', $location),
            [
                'email' => 'existing@example.com',
                'role' => 'member',
            ]
        );

        $response->assertSessionHasErrors(['email']);
    }

    public function test_member_cannot_send_invitation(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(
            route('locations.invitations.store', $location),
            [
                'email' => 'newmember@example.com',
                'role' => 'member',
            ]
        );

        $response->assertForbidden();
    }

    public function test_user_can_accept_invitation(): void
    {
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = \App\Models\LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => \App\Models\LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'user_id' => $invitedUser->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($invitedUser)->post(
            route('locations.invitations.accept', $invitation->token)
        );

        $response->assertRedirect();

        $this->assertTrue($location->hasUser($invitedUser));

        $invitation->refresh();
        $this->assertEquals('accepted', $invitation->status);
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = \App\Models\LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => \App\Models\LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'user_id' => $invitedUser->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->subDays(1), // Expired
        ]);

        $response = $this->actingAs($invitedUser)->post(
            route('locations.invitations.accept', $invitation->token)
        );

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $this->assertFalse($location->hasUser($invitedUser));
    }
}
