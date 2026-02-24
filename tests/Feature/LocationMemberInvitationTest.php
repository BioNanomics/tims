<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LocationMemberInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    // ──────────────────────────────────────────────────────
    //  store() — Send invitations
    // ──────────────────────────────────────────────────────

    public function test_admin_can_send_invitation_to_existing_user(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'invitee@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'invitee@example.com',
            'role' => 'member',
            'custom_message' => 'Welcome aboard!',
        ]);

        $response->assertRedirect(route('locations.users.index', $location));
        $response->assertSessionHas('success', 'Invitation sent successfully.');

        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'invitee@example.com',
            'type' => 'email_invitation',
            'role' => 'member',
            'custom_message' => 'Welcome aboard!',
            'user_id' => $invitee->id,
            'invited_by_user_id' => $admin->id,
            'status' => 'pending',
        ]);

        Notification::assertSentTo($invitee, LocationMemberInvitationNotification::class);
    }

    public function test_admin_can_send_invitation_to_nonexistent_user(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'newperson@example.com',
            'role' => 'inventory_manager',
        ]);

        $response->assertRedirect(route('locations.users.index', $location));
        $response->assertSessionHas('success', 'Invitation sent successfully.');

        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'newperson@example.com',
            'type' => 'email_invitation',
            'role' => 'inventory_manager',
            'user_id' => null,
            'invited_by_user_id' => $admin->id,
            'status' => 'pending',
        ]);

        // Notification sent via on-demand routing (not to a specific user)
        Notification::assertSentOnDemand(LocationMemberInvitationNotification::class);
    }

    public function test_invitation_rejected_for_already_existing_member(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $member = User::factory()->create(['email' => 'member@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($member, 'member');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'member@example.com',
            'role' => 'member',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['email' => 'This user is already a member of this location.']);

        $this->assertDatabaseMissing('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'member@example.com',
        ]);

        Notification::assertNothingSent();
    }

    public function test_invitation_rejected_for_duplicate_pending_invitation(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Create an existing pending invitation
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'invited@example.com',
            'role' => 'admin',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['email' => 'An invitation has already been sent to this email.']);

        Notification::assertNothingSent();
    }

    public function test_only_admin_can_send_invitations(): void
    {
        Notification::fake();

        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $response = $this->actingAs($member)->post(route('locations.invitations.store', $location), [
            'email' => 'someone@example.com',
            'role' => 'member',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'someone@example.com',
        ]);

        Notification::assertNothingSent();
    }

    public function test_inventory_manager_cannot_send_invitations(): void
    {
        Notification::fake();

        $manager = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($manager, 'inventory_manager');

        $response = $this->actingAs($manager)->post(route('locations.invitations.store', $location), [
            'email' => 'someone@example.com',
            'role' => 'member',
        ]);

        $response->assertForbidden();
        Notification::assertNothingSent();
    }

    public function test_store_validates_email_is_required(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'role' => 'member',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_store_validates_role_is_valid(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'test@example.com',
            'role' => 'superadmin',
        ]);

        $response->assertSessionHasErrors(['role']);
    }

    public function test_store_normalizes_email_to_lowercase(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $response = $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'Test@EXAMPLE.com',
            'role' => 'member',
        ]);

        $response->assertRedirect(route('locations.users.index', $location));

        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'email' => 'test@example.com',
        ]);
    }

    public function test_store_creates_audit_log(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'invitee@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'invitee@example.com',
            'role' => 'member',
        ]);

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'actor_user_id' => $admin->id,
            'target_user_id' => $invitee->id,
            'action' => 'invited',
        ]);
    }

    // ──────────────────────────────────────────────────────
    //  destroy() — Cancel pending invitations
    // ──────────────────────────────────────────────────────

    public function test_admin_can_cancel_pending_invitation(): void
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
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($admin)->delete(
            route('locations.invitations.destroy', [$location, $invitation])
        );

        $response->assertRedirect(route('locations.users.index', $location));
        $response->assertSessionHas('success', 'Invitation cancelled.');

        $this->assertDatabaseHas('location_pending_joins', [
            'id' => $invitation->id,
            'status' => 'expired',
        ]);
    }

    public function test_cannot_cancel_already_accepted_invitation(): void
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
            'status' => 'accepted',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($admin)->delete(
            route('locations.invitations.destroy', [$location, $invitation])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors(['invitation' => 'This invitation cannot be cancelled. It has already been processed.']);
    }

    public function test_cancel_expired_invitation_shows_info_message(): void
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
            'status' => 'pending',
            'expires_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($admin)->delete(
            route('locations.invitations.destroy', [$location, $invitation])
        );

        $response->assertRedirect(route('locations.users.index', $location));
        $response->assertSessionHas('info', 'Invitation was already expired and has been removed.');

        $this->assertDatabaseHas('location_pending_joins', [
            'id' => $invitation->id,
            'status' => 'expired',
        ]);
    }

    public function test_destroy_returns_404_for_invitation_from_different_location(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $otherLocation->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($admin)->delete(
            route('locations.invitations.destroy', [$location, $invitation])
        );

        $response->assertNotFound();
    }

    public function test_non_admin_cannot_cancel_invitation(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($member)->delete(
            route('locations.invitations.destroy', [$location, $invitation])
        );

        $response->assertForbidden();

        // Invitation status should remain unchanged
        $this->assertDatabaseHas('location_pending_joins', [
            'id' => $invitation->id,
            'status' => 'pending',
        ]);
    }

    // ──────────────────────────────────────────────────────
    //  show() — View invitation acceptance page
    // ──────────────────────────────────────────────────────

    public function test_user_can_view_valid_invitation(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->get(route('locations.invitations.show', $token));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Invitation')
            ->has('invitation')
            ->has('location')
        );
    }

    public function test_show_redirects_for_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('locations.invitations.show', 'invalid-token'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'Invalid invitation link.');
    }

    public function test_show_redirects_for_expired_invitation(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($user)->get(route('locations.invitations.show', $token));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation has expired or is no longer valid.');
    }

    public function test_show_redirects_already_member_to_location(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
        $location->addUser($user, 'member');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->get(route('locations.invitations.show', $token));

        $response->assertRedirect(route('locations.show', $location));
        $response->assertSessionHas('info', 'You are already a member of this location.');
    }

    // ──────────────────────────────────────────────────────
    //  accept() — Accept invitation
    // ──────────────────────────────────────────────────────

    public function test_user_can_accept_valid_invitation(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'inventory_manager',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->post(route('locations.invitations.accept', $token));

        $response->assertRedirect(route('locations.show', $location));
        $response->assertSessionHas('success', 'You have successfully joined ' . $location->name . '!');

        // Invitation marked as accepted
        $this->assertDatabaseHas('location_pending_joins', [
            'id' => $invitation->id,
            'status' => 'accepted',
            'user_id' => $user->id,
        ]);

        // User added to location with correct role
        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('inventory_manager', $location->getUserRole($user));
    }

    public function test_accept_creates_audit_log(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $this->actingAs($user)->post(route('locations.invitations.accept', $token));

        $this->assertDatabaseHas('location_member_audit_logs', [
            'location_id' => $location->id,
            'actor_user_id' => $user->id,
            'target_user_id' => $user->id,
            'action' => 'invitation_accepted',
        ]);
    }

    public function test_accept_rejects_expired_invitation(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($user)->post(route('locations.invitations.accept', $token));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation is invalid or has expired.');

        // User should not be added to location
        $this->assertFalse($location->hasUser($user));
    }

    public function test_accept_rejects_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('locations.invitations.accept', 'totally-invalid-token'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation is invalid or has expired.');
    }

    public function test_accept_rejects_already_accepted_invitation(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'member',
            'status' => 'accepted',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->post(route('locations.invitations.accept', $token));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation is invalid or has expired.');
    }

    public function test_accept_assigns_correct_admin_role(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $token = LocationPendingJoin::generateToken();
        LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $user->email,
            'token' => $token,
            'invited_by_user_id' => $admin->id,
            'user_id' => $user->id,
            'role' => 'admin',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $this->actingAs($user)->post(route('locations.invitations.accept', $token));

        $this->assertTrue($location->hasUser($user));
        $this->assertEquals('admin', $location->getUserRole($user));
    }
}
