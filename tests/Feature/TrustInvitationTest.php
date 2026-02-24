<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use App\Notifications\TrustRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrustInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    // ─── Show invitation page ───────────────────────────────────────

    public function test_show_invitation_page_with_valid_token_lists_eligible_locations(): void
    {
        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $adminLocation = Location::factory()->create();
        $adminLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Trust/Invitation')
            ->where('token', $token->token)
            ->where('isValid', true)
            ->where('error', null)
            ->where('invitingLocation.id', $invitingLocation->id)
            ->where('invitingLocation.name', $invitingLocation->name)
            ->has('eligibleLocations', 1)
            ->where('eligibleLocations.0.id', $adminLocation->id)
            ->where('eligibleLocations.0.name', $adminLocation->name)
        );
    }

    public function test_show_only_lists_locations_where_user_has_manage_trust_permission(): void
    {
        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();

        $adminLocation = Location::factory()->create(['name' => 'Admin Location']);
        $adminLocation->addUser($user, 'admin');

        $memberLocation = Location::factory()->create(['name' => 'Member Location']);
        $memberLocation->addUser($user, 'member');

        $inventoryManagerLocation = Location::factory()->create(['name' => 'Inventory Manager Location']);
        $inventoryManagerLocation->addUser($user, 'inventory_manager');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('eligibleLocations', 1)
            ->where('eligibleLocations.0.id', $adminLocation->id)
        );
    }

    public function test_show_excludes_inviting_location_from_eligible_locations(): void
    {
        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($user, 'admin');

        $otherLocation = Location::factory()->create();
        $otherLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('eligibleLocations', 1)
            ->where('eligibleLocations.0.id', $otherLocation->id)
        );
    }

    public function test_show_with_nonexistent_token_redirects_with_error(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', 'nonexistent-token-string')
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'Invalid invitation link.');
    }

    public function test_show_with_expired_token_shows_error_in_page(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->expired()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('isValid', false)
            ->where('error', 'This invitation has expired.')
        );
    }

    public function test_show_with_inactive_token_shows_error_in_page(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->inactive()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('isValid', false)
            ->where('error', 'This invitation has been revoked.')
        );
    }

    public function test_show_with_fully_used_token_shows_error_in_page(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->fullyUsed()->create([
            'location_id' => $location->id,
            'max_uses' => 3,
            'uses_count' => 3,
        ]);

        $response = $this->actingAs($user)->get(
            route('trust-invitations.show', $token->token)
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('isValid', false)
            ->where('error', 'This invitation has already been used.')
        );
    }

    // ─── Request trust relationship ─────────────────────────────────

    public function test_request_trust_via_valid_token_creates_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'always',
                'allow_inventory_browsing' => true,
            ]
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('trust_relationships', [
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
            'invitation_token_id' => $token->id,
            'status' => 'pending',
            'requester_charge_setting' => 'always',
            'requester_allow_inventory_browsing' => true,
        ]);
    }

    public function test_request_trust_increments_token_usage_count(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->unlimited()->create([
            'location_id' => $invitingLocation->id,
            'uses_count' => 0,
        ]);

        $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'id' => $token->id,
            'uses_count' => 1,
        ]);
    }

    public function test_request_trust_notifies_admins_of_inviting_location(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingAdmin = User::factory()->create();
        $invitingLocation->addUser($invitingAdmin, 'admin');

        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'never',
                'allow_inventory_browsing' => false,
            ]
        );

        Notification::assertSentTo($invitingAdmin, TrustRequestNotification::class);
    }

    public function test_request_blocked_with_nonexistent_token(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', 'nonexistent-token'),
            [
                'requesting_location_id' => 1,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'Invalid invitation link.');
    }

    public function test_request_blocked_with_expired_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->expired()->create();

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $location->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation has expired.');

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $location->id,
        ]);
    }

    public function test_request_blocked_with_inactive_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->inactive()->create();

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $location->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation has been revoked.');

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $location->id,
        ]);
    }

    public function test_request_blocked_with_fully_used_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->fullyUsed()->create([
            'max_uses' => 1,
            'uses_count' => 1,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $location->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', 'This invitation has already been used.');

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $location->id,
        ]);
    }

    public function test_request_blocked_with_self_trust_attempt(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $location->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'You cannot create a trust relationship with your own location.');

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $location->id,
            'requested_location_id' => $location->id,
        ]);
    }

    public function test_request_blocked_when_pending_relationship_exists(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
            'status' => 'pending',
        ]);

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'A trust request is already pending between these locations.');
    }

    public function test_request_blocked_when_approved_relationship_exists(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $invitingLocation->id,
            'requested_location_id' => $requestingLocation->id,
        ]);

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'A trust relationship already exists between these locations.');
    }

    public function test_request_blocked_when_rejected_relationship_exists(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        TrustRelationship::factory()->rejected()->create([
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
        ]);

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'A previous trust request was rejected. Please contact the location directly.');
    }

    public function test_request_blocked_when_revoked_relationship_exists(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by_location_id' => $requestingLocation->id,
        ]);

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'A previous trust relationship was revoked. Please contact the location directly.');
    }

    public function test_request_blocked_for_user_without_manage_trust_permission(): void
    {
        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($user, 'member');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertForbidden();

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
        ]);
    }

    public function test_request_blocked_for_user_without_access_to_requesting_location(): void
    {
        $user = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $requestingLocation = Location::factory()->create();
        // User is NOT a member of requestingLocation

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
        ]);

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            [
                'requesting_location_id' => $requestingLocation->id,
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => false,
            ]
        );

        $response->assertSessionHas('error', 'You do not have access to the selected location.');

        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
        ]);
    }

    public function test_request_validates_required_fields(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create();

        $response = $this->actingAs($user)->post(
            route('trust-invitations.request', $token->token),
            []
        );

        $response->assertSessionHasErrors(['requesting_location_id', 'charge_setting', 'allow_inventory_browsing']);
    }

    public function test_unauthenticated_user_cannot_access_show(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $response = $this->get(route('trust-invitations.show', $token->token));

        $response->assertRedirect(route('login'));
    }

    public function test_unauthenticated_user_cannot_access_request(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $response = $this->post(route('trust-invitations.request', $token->token));

        $response->assertRedirect(route('login'));
    }
}
