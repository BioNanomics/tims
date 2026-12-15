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

    public function test_admin_cannot_suspend_self(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/{$admin->id}/suspend");

        // Controller returns validation error for self suspension attempt
        $response->assertRedirect();
        $response->assertSessionHasErrors('user');
        $this->assertFalse($location->fresh()->isUserSuspended($admin));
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

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
        $this->assertNotSame('Hacked Name', $location->fresh()->name);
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

    public function test_admin_can_change_other_admin_role(): void
    {
        $admin1 = User::factory()->create();
        $admin2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin1, 'admin');
        $location->addUser($admin2, 'admin');

        $response = $this->actingAs($admin1)->patch("/locations/{$location->id}/users/{$admin2->id}", [
            'role' => 'member',
        ]);

        // Admin can change another admin's role
        $response->assertRedirect();
        $this->assertEquals('member', $location->fresh()->getUserRole($admin2));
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

        // User logs in (factory's default plaintext password — see UserFactory::definition())
        $response = $this->post('/login', [
            'email' => $existingUser->email,
            'password' => 'Password123!',
        ]);

        // Login must have actually succeeded, not merely redirected back via
        // back()'s "previous URL" fallback on a failed-validation response
        $this->assertAuthenticatedAs($existingUser);

        // Should redirect back to the join link page
        $response->assertRedirect("/locations/join/{$token->token}");

        // And that redirect must land on the join page itself, not bounce elsewhere
        $followUp = $this->get("/locations/join/{$token->token}");
        $followUp->assertOk();
        $followUp->assertInertia(fn ($page) => $page
            ->component('Locations/Join')
            ->where('token', $token->token)
        );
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

        // User registers a new account (via the real endpoint, so email_verified_at is null,
        // matching a genuine new registrant)
        $response = $this->post('/register', [
            'name' => 'New User',
            'email' => 'newuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        // Should redirect back to the join link page
        $response->assertRedirect("/locations/join/{$token->token}");

        $newUser = User::where('email', 'newuser@example.com')->firstOrFail();
        $this->assertNull($newUser->email_verified_at);

        // Following that redirect must land on the join page, not get intercepted by the
        // email-verification gate (regression test for issue #199)
        $followUp = $this->get("/locations/join/{$token->token}");
        $followUp->assertOk();
        $followUp->assertInertia(fn ($page) => $page
            ->component('Locations/Join')
            ->where('token', $token->token)
        );
    }

    public function test_unverified_new_user_can_submit_join_request_via_join_link(): void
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

        // Register a brand-new (unverified) user directly via the real endpoint
        $this->post('/register', [
            'name' => 'New User',
            'email' => 'newuser2@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $newUser = User::where('email', 'newuser2@example.com')->firstOrFail();
        $this->assertNull($newUser->email_verified_at);

        $response = $this->actingAs($newUser)->post("/locations/join/{$token->token}");

        $response->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'user_id' => $newUser->id,
            'type' => 'join_link_request',
            'status' => 'pending',
        ]);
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
        $admin = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'new@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $this->actingAs($admin)->post("/locations/{$location->id}/users", [
            'email' => 'new@example.com',
            'role' => 'member',
        ]);

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'member_added',
            'target_user_id' => $newMember->id,
            'actor_user_id' => $admin->id,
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

    // ========== UNIFIED ADD MEMBER TESTS ==========

    public function test_unified_add_member_adds_existing_user_directly(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $existingUser = User::factory()->create(['email' => 'existing@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/add-member", [
            'email' => 'existing@example.com',
            'role' => 'member',
            'custom_message' => 'Welcome!',
        ]);

        $response->assertRedirect("/locations/{$location->id}/users");
        $response->assertSessionHas('success', 'User added successfully.');

        // User should be added directly
        $this->assertTrue($location->hasUser($existingUser));
        $this->assertEquals('member', $location->getUserRole($existingUser));

        // No invitation should be created
        $this->assertDatabaseMissing('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'existing@example.com',
        ]);

        // No notification should be sent
        Notification::assertNothingSent();

        // Audit log should be created
        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'member_added',
            'target_user_id' => $existingUser->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_unified_add_member_sends_invitation_for_new_email(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/add-member", [
            'email' => 'newuser@example.com',
            'role' => 'inventory_manager',
            'custom_message' => 'Join our team!',
        ]);

        $response->assertRedirect("/locations/{$location->id}/users");
        $response->assertSessionHas('success', 'Invitation sent successfully.');

        // Invitation should be created
        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'newuser@example.com',
            'role' => 'inventory_manager',
            'type' => 'email_invitation',
            'custom_message' => 'Join our team!',
        ]);

        // Audit log should be created
        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'action' => 'invited',
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_unified_add_member_prevents_duplicate_members(): void
    {
        $admin = User::factory()->create();
        $existingMember = User::factory()->create(['email' => 'member@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($existingMember, 'member');

        $response = $this->actingAs($admin)->post("/locations/{$location->id}/users/add-member", [
            'email' => 'member@example.com',
            'role' => 'admin',
        ]);

        $response->assertSessionHasErrors(['email' => 'This user is already a member of this location.']);
    }

    public function test_unified_add_member_requires_invite_permission_for_new_users(): void
    {
        $inventoryManager = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $response = $this->actingAs($inventoryManager)->post("/locations/{$location->id}/users/add-member", [
            'email' => 'newuser@example.com',
            'role' => 'member',
        ]);

        // Inventory managers don't have inviteMembers permission
        $response->assertForbidden();
    }

    public function test_unified_add_member_requires_manage_permission_for_existing_users(): void
    {
        $inventoryManager = User::factory()->create();
        $existingUser = User::factory()->create(['email' => 'existing@example.com']);
        $location = Location::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');

        $response = $this->actingAs($inventoryManager)->post("/locations/{$location->id}/users/add-member", [
            'email' => 'existing@example.com',
            'role' => 'member',
        ]);

        // Inventory managers don't have manageUsers permission
        $response->assertForbidden();
    }
}
