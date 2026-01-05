<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use App\Notifications\LocationMemberInvitationNotification;
use Tests\TestCase;

class LocationMemberTest extends TestCase
{
    use RefreshDatabase;

    // ========== MEMBERS LIST TESTS ==========

    public function test_admin_can_view_members_list(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $response = $this->actingAs($admin)->get("/locations/{$location->id}/users");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Users/Index')
            ->has('users', 2)
            ->has('pendingInvitations')
            ->has('joinLinks')
            ->has('auditLogs')
            ->has('availableRoles')
            ->has('can')
        );
    }

    public function test_member_can_view_members_list(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $response = $this->actingAs($member)->get("/locations/{$location->id}/users");

        $response->assertOk();
    }

    // ========== SUSPEND/UNSUSPEND TESTS ==========

    public function test_admin_can_suspend_member(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/{$member->id}/suspend");

        $response->assertRedirect();
        $this->assertTrue($location->fresh()->isUserSuspended($member));
        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'suspended',
            'target_user_id' => $member->id,
        ]);
    }

    public function test_admin_can_unsuspend_member(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');
        $location->suspendUser($member, $admin);

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/{$member->id}/unsuspend");

        $response->assertRedirect();
        $this->assertFalse($location->fresh()->isUserSuspended($member));
    }

    public function test_cannot_suspend_owner(): void
    {
        $admin = User::factory()->create();
        $owner = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/{$owner->id}/suspend");

        // Controller returns validation error for owner suspension attempt
        $response->assertRedirect();
        $response->assertSessionHasErrors('user');
        $this->assertFalse($location->fresh()->isUserSuspended($owner));
    }

    public function test_member_cannot_suspend_other_member(): void
    {
        $member1 = User::factory()->create();
        $member2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member1, 'member');
        $location->addUser($member2, 'member');

        $response = $this->actingAs($member1)->post("/locations/{$location->id}/users/{$member2->id}/suspend");

        $response->assertForbidden();
    }

    public function test_suspended_user_cannot_access_location_resources(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');
        $location->suspendUser($member, $admin);

        // Suspended user should be denied when trying to update location
        $response = $this->actingAs($member)->put("/locations/{$location->id}", [
            'name' => 'Hacked Name',
        ]);

        $response->assertForbidden();
    }

    // ========== ROLE CHANGE TESTS ==========

    public function test_admin_can_change_member_role(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $response = $this->actingAs($admin)->patch("/locations/{$location->id}/users/{$member->id}", [
            'role' => 'inventory_manager',
        ]);

        $response->assertRedirect();
        $this->assertEquals('inventory_manager', $location->fresh()->getUserRole($member));
    }

    public function test_cannot_change_owner_role(): void
    {
        $admin = User::factory()->create();
        $owner = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->patch("/locations/{$location->id}/users/{$owner->id}", [
            'role' => 'member',
        ]);

        // Controller returns validation error for owner role change attempt
        $response->assertRedirect();
        $response->assertSessionHasErrors('role');
        $this->assertEquals('owner', $location->fresh()->getUserRole($owner));
    }

    // ========== JOIN LINK TESTS ==========

    public function test_admin_can_create_join_link(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/join-links", [
            'expires_in_days' => 7,
            'max_uses' => 10,
            'default_role' => 'member',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('location_join_tokens', [
            'location_id' => $location->id,
            'created_by_user_id' => $admin->id,
            'default_role' => 'member',
            'max_uses' => 10,
            'is_active' => true,
        ]);
    }

    public function test_member_cannot_create_join_link(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $response = $this->actingAs($member)->post("/locations/{$location->id}/join-links", [
            'expires_in_days' => 7,
            'default_role' => 'member',
        ]);

        $response->assertForbidden();
    }

    public function test_user_can_join_via_link(): void
    {
        $admin = User::factory()->create();
        $newUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        $response = $this->actingAs($newUser)->post("/locations/join/{$token->token}");

        // Now it should redirect to dashboard with a pending request message
        $response->assertRedirect(route('dashboard'));

        // User should NOT be added to location yet
        $this->assertFalse($location->fresh()->hasUser($newUser));

        // But there should be a pending join request
        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'user_id' => $newUser->id,
            'type' => 'join_link_request',
            'status' => 'pending',
            'role' => 'member',
        ]);

        // Token uses count should be incremented
        $this->assertEquals(1, $token->fresh()->uses_count);
    }

    public function test_expired_join_link_fails(): void
    {
        $admin = User::factory()->create();
        $newUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->subDays(1), // Expired
            'default_role' => 'member',
            'is_active' => true,
        ]);

        $response = $this->actingAs($newUser)->post("/locations/join/{$token->token}");

        $response->assertRedirect(route('dashboard'));
        $this->assertFalse($location->fresh()->hasUser($newUser));
    }

    public function test_max_uses_join_link_fails_after_limit(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'max_uses' => 1,
            'uses_count' => 1, // Already used
            'is_active' => true,
        ]);

        $newUser = User::factory()->create();
        $response = $this->actingAs($newUser)->post("/locations/join/{$token->token}");

        $response->assertRedirect(route('dashboard'));
        $this->assertFalse($location->fresh()->hasUser($newUser));
    }

    public function test_admin_can_revoke_join_link(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->delete("/locations/{$location->id}/join-links/{$token->id}");

        $response->assertRedirect();
        $this->assertFalse($token->fresh()->is_active);
    }

    public function test_unauthenticated_user_redirected_to_login_with_intended_url(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // Unauthenticated user tries to access join link
        $response = $this->get("/locations/join/{$token->token}");

        // Should redirect to login
        $response->assertRedirect(route('login'));

        // The intended URL should be stored in the session
        $this->assertEquals(
            url("/locations/join/{$token->token}"),
            session('url.intended')
        );
    }

    public function test_user_can_login_and_redirect_to_join_link(): void
    {
        $admin = User::factory()->create();
        $existingUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // Simulate the flow: unauthenticated user clicks join link
        $this->get("/locations/join/{$token->token}");

        // User logs in
        $response = $this->post('/login', [
            'email' => $existingUser->email,
            'password' => 'password',
        ]);

        // Should redirect back to the join link page
        $response->assertRedirect("/locations/join/{$token->token}");
    }

    public function test_user_can_register_and_redirect_to_join_link(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // Simulate the flow: unauthenticated user clicks join link
        $this->get("/locations/join/{$token->token}");

        // User registers a new account
        $response = $this->post('/register', [
            'name' => 'New User',
            'email' => 'newuser@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        // Should redirect back to the join link page
        $response->assertRedirect("/locations/join/{$token->token}");
    }

    // ========== INVITATION TESTS ==========

    public function test_admin_can_send_invitation(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/invitations", [
            'email' => 'newuser@example.com',
            'role' => 'member',
            'custom_message' => 'Welcome to our team!',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'newuser@example.com',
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

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/invitations", [
            'email' => 'existing@example.com',
            'role' => 'member',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_user_can_accept_invitation(): void
    {
        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'user_id' => $invitedUser->id,
            'role' => 'inventory_manager',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($invitedUser)->post("/locations/invitations/{$invitation->token}/accept");

        $response->assertRedirect(route('locations.show', $location));
        $this->assertTrue($location->fresh()->hasUser($invitedUser));
        $this->assertEquals('inventory_manager', $location->fresh()->getUserRole($invitedUser));
        $this->assertEquals('accepted', $invitation->fresh()->status);
    }

    public function test_expired_invitation_fails(): void
    {
        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'user_id' => $invitedUser->id,
            'role' => 'member',
            'expires_at' => now()->subDays(1), // Expired
        ]);

        $response = $this->actingAs($invitedUser)->post("/locations/invitations/{$invitation->token}/accept");

        $response->assertRedirect(route('dashboard'));
        $this->assertFalse($location->fresh()->hasUser($invitedUser));
    }

    public function test_admin_can_cancel_invitation(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'role' => 'member',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($admin)->delete("/locations/{$location->id}/invitations/{$invitation->id}");

        $response->assertRedirect();
        $this->assertEquals('expired', $invitation->fresh()->status);
    }

    // ========== JOIN REQUEST APPROVAL TESTS ==========

    public function test_admin_can_approve_join_request(): void
    {
        $admin = User::factory()->create();
        $requestingUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create a join token
        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // User requests to join
        $this->actingAs($requestingUser)->post("/locations/join/{$token->token}");

        // Get the pending join request
        $pendingJoin = LocationPendingJoin::where('user_id', $requestingUser->id)
            ->where('location_id', $location->id)
            ->first();

        // Admin approves the request
        $response = $this->actingAs($admin)->post("/locations/{$location->id}/pending-joins/{$pendingJoin->id}/approve");

        $response->assertRedirect(route('locations.users.index', $location));

        // User should now be a member
        $this->assertTrue($location->fresh()->hasUser($requestingUser));
        $this->assertEquals('member', $location->fresh()->getUserRole($requestingUser));

        // Pending join should be marked as approved
        $this->assertEquals('approved', $pendingJoin->fresh()->status);
        $this->assertEquals($admin->id, $pendingJoin->fresh()->responded_by_user_id);

        // Should be logged
        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'join_request_approved',
            'target_user_id' => $requestingUser->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_admin_can_reject_join_request(): void
    {
        $admin = User::factory()->create();
        $requestingUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create a join token
        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // User requests to join
        $this->actingAs($requestingUser)->post("/locations/join/{$token->token}");

        // Get the pending join request
        $pendingJoin = LocationPendingJoin::where('user_id', $requestingUser->id)
            ->where('location_id', $location->id)
            ->first();

        // Admin rejects the request
        $response = $this->actingAs($admin)->post("/locations/{$location->id}/pending-joins/{$pendingJoin->id}/reject");

        $response->assertRedirect(route('locations.users.index', $location));

        // User should NOT be a member
        $this->assertFalse($location->fresh()->hasUser($requestingUser));

        // Pending join should be marked as rejected
        $this->assertEquals('rejected', $pendingJoin->fresh()->status);
        $this->assertEquals($admin->id, $pendingJoin->fresh()->responded_by_user_id);

        // Should be logged
        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'join_request_denied',
            'target_user_id' => $requestingUser->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_duplicate_join_request_is_prevented(): void
    {
        $admin = User::factory()->create();
        $requestingUser = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create a join token
        $token = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // User requests to join
        $this->actingAs($requestingUser)->post("/locations/join/{$token->token}");

        // User tries to request again
        $response = $this->actingAs($requestingUser)->post("/locations/join/{$token->token}");

        $response->assertRedirect(route('dashboard'));

        // Should only have one pending request
        $this->assertEquals(1, LocationPendingJoin::where('user_id', $requestingUser->id)
            ->where('location_id', $location->id)
            ->where('status', 'pending')
            ->count());
    }

    // ========== AUDIT LOG TESTS ==========

    public function test_member_addition_is_logged(): void
    {
        $owner = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'new@example.com']);
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');

        $this->actingAs($owner)->post("/locations/{$location->id}/users", [
            'email' => 'new@example.com',
            'role' => 'member',
        ]);

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'member_added',
            'target_user_id' => $newMember->id,
            'actor_user_id' => $owner->id,
        ]);
    }

    public function test_role_change_is_logged(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $this->actingAs($admin)->patch("/locations/{$location->id}/users/{$member->id}", [
            'role' => 'inventory_manager',
        ]);

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'role_changed',
            'target_user_id' => $member->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_member_removal_is_logged(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $this->actingAs($admin)->delete("/locations/{$location->id}/users/{$member->id}");

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'member_removed',
            'target_user_id' => $member->id,
            'actor_user_id' => $admin->id,
        ]);
    }
}
