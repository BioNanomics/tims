<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationContact;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\TrustRelationshipTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_user_can_create_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationships', [
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);
    }

    public function test_user_can_approve_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship), [
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationships', [
            'id' => $trustRelationship->id,
            'status' => 'approved',
        ]);

        // Check that balance was initialized
        $trustRelationship->refresh();
        $this->assertEquals(0, $trustRelationship->balance);
    }

    public function test_user_can_reject_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.reject', $trustRelationship));

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationships', [
            'id' => $trustRelationship->id,
            'status' => 'rejected',
        ]);
    }

    public function test_user_can_credit_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Credit now creates an adjustment request, not an immediate balance change
        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'amount' => 100.50,
                'description' => 'Initial credit',
            ]
        );

        $response->assertRedirect();

        // Balance should not change yet (requires approval)
        $trustRelationship->refresh();
        $this->assertEquals(0, $trustRelationship->balance);

        // But an adjustment request should be created
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => 100.50,
            'type' => 'credit',
            'description' => 'Initial credit',
            'status' => 'pending',
        ]);
    }

    public function test_user_can_debit_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
        ]);
        // Set balance directly since it's not fillable for security reasons
        $trustRelationship->forceFill(['balance' => 100])->save();
        $trustRelationship->refresh();

        // Debit now creates an adjustment request, not an immediate balance change
        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'amount' => 25.75,
                'description' => 'Debit for transfer',
            ]
        );

        $response->assertRedirect();

        // Balance should not change yet (requires approval)
        $trustRelationship->refresh();
        $this->assertEquals(100, $trustRelationship->balance);

        // But an adjustment request should be created
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => 25.75,
            'type' => 'debit',
            'description' => 'Debit for transfer',
            'status' => 'pending',
        ]);
    }

    public function test_user_can_update_trust_relationship_settings(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'emergency_override' => false,
            'requester_charge_setting' => 'ask',
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'emergency_override' => true,
                'notes' => 'Emergency override enabled for testing',
                'charge_setting' => 'always',
            ]
        );

        $response->assertRedirect();
        $trustRelationship->refresh();
        $this->assertTrue($trustRelationship->emergency_override);
        $this->assertEquals('Emergency override enabled for testing', $trustRelationship->notes);
        $this->assertEquals('always', $trustRelationship->requester_charge_setting);
    }

    public function test_description_is_required_for_credit(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'amount' => 100.50,
                'description' => '', // Empty description
            ]
        );

        $response->assertSessionHasErrors('description');
    }

    public function test_description_must_be_at_least_3_characters(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'amount' => 100.50,
                'description' => 'ab', // Too short
            ]
        );

        $response->assertSessionHasErrors('description');
    }

    public function test_global_admin_trust_request_is_auto_approved(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $response = $this->actingAs($globalAdmin)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $response->assertRedirect();

        // Trust relationship should be auto-approved
        $this->assertDatabaseHas('trust_relationships', [
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
        ]);

        // Balance should be initialized
        $trustRelationship = TrustRelationship::where('requester_location_id', $location1->id)
            ->where('requested_location_id', $location2->id)
            ->first();
        $this->assertEquals(0, $trustRelationship->balance);
    }

    public function test_member_cannot_create_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $response->assertForbidden();
    }

    public function test_inventory_manager_cannot_create_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        $response = $this->actingAs($user)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $response->assertForbidden();
    }

    public function test_member_cannot_approve_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'member');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship), [
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertForbidden();
    }

    public function test_inventory_manager_cannot_approve_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'inventory_manager');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship), [
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertForbidden();
    }

    public function test_member_cannot_reject_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'member');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.reject', $trustRelationship));

        $response->assertForbidden();
    }

    public function test_inventory_manager_cannot_reject_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'inventory_manager');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.reject', $trustRelationship));

        $response->assertForbidden();
    }

    public function test_member_cannot_revoke_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'member');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->delete(route('locations.trust-relationships.destroy', [$location1, $trustRelationship]));

        $response->assertForbidden();
    }

    public function test_inventory_manager_cannot_revoke_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->delete(route('locations.trust-relationships.destroy', [$location1, $trustRelationship]));

        $response->assertForbidden();
    }

    public function test_admin_can_credit_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(route('locations.trust-balance-adjustment-requests.request-credit', [
            'location' => $location1,
            'trustedLocation' => $location2,
        ]), [
            'amount' => 100,
            'description' => 'Test credit adjustment',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $location1->id,
            'type' => 'credit',
            'amount' => 100,
            'status' => 'pending',
        ]);
    }

    public function test_admin_can_debit_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 100,
        ]);

        $response = $this->actingAs($user)->post(route('locations.trust-balance-adjustment-requests.request-debit', [
            'location' => $location1,
            'trustedLocation' => $location2,
        ]), [
            'amount' => 50,
            'description' => 'Test debit adjustment',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $location1->id,
            'type' => 'debit',
            'amount' => 50,
            'status' => 'pending',
        ]);
    }

    public function test_admin_can_update_trust_relationship_settings(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->patch(route('locations.trust-accounts.update', [
            'location' => $location1,
            'trustedLocation' => $location2,
        ]), [
            'charge_setting' => 'always',
            'emergency_override' => true,
            'notes' => 'Test notes',
        ]);

        $response->assertRedirect();
        $trustRelationship->refresh();
        $this->assertEquals('always', $trustRelationship->requester_charge_setting);
        $this->assertTrue($trustRelationship->emergency_override);
        $this->assertEquals('Test notes', $trustRelationship->notes);
    }

    public function test_show_page_includes_partner_location_details_from_requester_perspective(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create([
            'description' => 'Location 1 Description',
            'contact_email' => 'location1@example.com',
            'contact_phone' => '555-111-1111',
        ]);
        $location2 = Location::factory()->create([
            'description' => 'Location 2 Description',
            'contact_email' => 'location2@example.com',
            'contact_phone' => '555-222-2222',
        ]);

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->where('partnerLocation.id', $location2->id)
            ->where('partnerLocation.name', $location2->name)
            ->where('partnerLocation.description', 'Location 2 Description')
            ->where('partnerLocation.contact_email', 'location2@example.com')
            ->where('partnerLocation.contact_phone', '555-222-2222')
        );
    }

    public function test_show_page_includes_partner_location_details_from_requested_perspective(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create([
            'description' => 'Location 1 Description',
            'contact_email' => 'location1@example.com',
            'contact_phone' => '555-111-1111',
        ]);
        $location2 = Location::factory()->create([
            'description' => 'Location 2 Description',
            'contact_email' => 'location2@example.com',
            'contact_phone' => '555-222-2222',
        ]);

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location2,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->where('partnerLocation.id', $location1->id)
            ->where('partnerLocation.name', $location1->name)
            ->where('partnerLocation.description', 'Location 1 Description')
            ->where('partnerLocation.contact_email', 'location1@example.com')
            ->where('partnerLocation.contact_phone', '555-111-1111')
        );
    }

    public function test_show_page_includes_only_contacts_with_display_to_trusted_enabled(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        // Create contacts for location2 (the partner location)
        $visibleContact1 = LocationContact::create([
            'location_id' => $location2->id,
            'name' => 'Visible Contact 1',
            'email' => 'visible1@example.com',
            'display_to_trusted' => true,
        ]);

        $visibleContact2 = LocationContact::create([
            'location_id' => $location2->id,
            'name' => 'Visible Contact 2',
            'email' => 'visible2@example.com',
            'display_to_trusted' => true,
        ]);

        $hiddenContact = LocationContact::create([
            'location_id' => $location2->id,
            'name' => 'Hidden Contact',
            'email' => 'hidden@example.com',
            'display_to_trusted' => false,
        ]);

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->has('partnerContacts', 2)
            ->where('partnerContacts.0.name', 'Visible Contact 1')
            ->where('partnerContacts.0.email', 'visible1@example.com')
            ->where('partnerContacts.1.name', 'Visible Contact 2')
            ->where('partnerContacts.1.email', 'visible2@example.com')
        );
    }

    public function test_show_page_excludes_contacts_with_display_to_trusted_disabled(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        // Create only hidden contacts for location2
        LocationContact::create([
            'location_id' => $location2->id,
            'name' => 'Hidden Contact 1',
            'email' => 'hidden1@example.com',
            'display_to_trusted' => false,
        ]);

        LocationContact::create([
            'location_id' => $location2->id,
            'name' => 'Hidden Contact 2',
            'email' => 'hidden2@example.com',
            'display_to_trusted' => false,
        ]);

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->has('partnerContacts', 0) // Should have no contacts
        );
    }

    // ==========================================
    // Trust Invitation Token Tests
    // ==========================================

    public function test_owner_can_create_invitation_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.trust-invitation-tokens.store', $location), [
            'expires_in_days' => 7,
            'max_uses' => 1,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
            'max_uses' => 1,
            'uses_count' => 0,
            'is_active' => true,
        ]);
    }

    public function test_owner_can_create_unlimited_use_invitation_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.trust-invitation-tokens.store', $location), [
            'expires_in_days' => 7,
            'max_uses' => 0, // 0 should be converted to null for unlimited uses
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
            'max_uses' => null, // Should be stored as null
            'uses_count' => 0,
            'is_active' => true,
        ]);
    }

    public function test_member_cannot_create_invitation_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(route('locations.trust-invitation-tokens.store', $location), [
            'expires_in_days' => 7,
            'max_uses' => 1,
        ]);

        $response->assertForbidden();
    }

    public function test_owner_can_revoke_invitation_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->delete(route('locations.trust-invitation-tokens.destroy', [
            'location' => $location->id,
            'token' => $token->id,
        ]));

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'id' => $token->id,
            'is_active' => false,
        ]);
    }

    public function test_user_can_view_invitation_page(): void
    {
        $invitingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($invitingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $requestingUser = User::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($requestingUser, 'admin');

        $response = $this->actingAs($requestingUser)->get(route('trust-invitations.show', $token->token));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Trust/Invitation')
            ->has('invitingLocation')
            ->where('invitingLocation.name', $invitingLocation->name)
            ->where('isValid', true)
        );
    }

    public function test_user_can_request_trust_via_invitation(): void
    {
        $invitingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($invitingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $requestingUser = User::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($requestingUser, 'admin');

        $response = $this->actingAs($requestingUser)->post(route('trust-invitations.request', $token->token), [
            'requesting_location_id' => $requestingLocation->id,
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('trust_relationships', [
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
            'invitation_token_id' => $token->id,
            'status' => 'pending',
        ]);

        // Token uses count should be incremented
        $token->refresh();
        $this->assertEquals(1, $token->uses_count);
    }

    public function test_expired_invitation_token_shows_error(): void
    {
        $invitingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($invitingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->expired()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $requestingUser = User::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($requestingUser, 'admin');

        $response = $this->actingAs($requestingUser)->get(route('trust-invitations.show', $token->token));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Trust/Invitation')
            ->where('isValid', false)
            ->has('error')
        );
    }

    public function test_fully_used_invitation_token_shows_error(): void
    {
        $invitingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($invitingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->fullyUsed()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $requestingUser = User::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($requestingUser, 'admin');

        $response = $this->actingAs($requestingUser)->get(route('trust-invitations.show', $token->token));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Trust/Invitation')
            ->where('isValid', false)
        );
    }

    public function test_cannot_request_trust_with_own_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('trust-invitations.request', $token->token), [
            'requesting_location_id' => $location->id,
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertDatabaseMissing('trust_relationships', [
            'requester_location_id' => $location->id,
            'requested_location_id' => $location->id,
        ]);
    }

    public function test_cannot_request_trust_when_relationship_already_exists(): void
    {
        $invitingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create();
        $invitingLocation->addUser($invitingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $requestingUser = User::factory()->create();
        $requestingLocation = Location::factory()->create();
        $requestingLocation->addUser($requestingUser, 'admin');

        // Create existing relationship
        TrustRelationship::create([
            'requester_location_id' => $requestingLocation->id,
            'requested_location_id' => $invitingLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($requestingUser)->post(route('trust-invitations.request', $token->token), [
            'requesting_location_id' => $requestingLocation->id,
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    public function test_user_can_update_allow_inventory_browsing_setting(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requester_allow_inventory_browsing' => false,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'charge_setting' => 'ask',
                'allow_inventory_browsing' => true,
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_relationships', [
            'id' => $trustRelationship->id,
            'requester_allow_inventory_browsing' => true,
        ]);
    }

    public function test_user_can_browse_trusted_location_inventory_when_granted(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        // Location2 grants inventory browsing to location1
        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get(
            route('trusted-inventory.index', $location2)
        );

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('TrustedInventory/Index')
            ->has('trustedLocation')
            ->has('items')
        );
    }

    public function test_user_cannot_browse_trusted_location_inventory_when_not_granted(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        // Trust relationship exists but inventory browsing is NOT granted
        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => false,
        ]);

        $response = $this->actingAs($user)->get(
            route('trusted-inventory.index', $location2)
        );

        $response->assertStatus(403);
    }

    public function test_user_cannot_browse_inventory_without_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        // No trust relationship exists
        $response = $this->actingAs($user)->get(
            route('trusted-inventory.index', $location2)
        );

        $response->assertStatus(403);
    }

    public function test_member_cannot_browse_trusted_inventory(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        // User is only a member, not inventory_manager
        $location1->addUser($user, 'member');

        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get(
            route('trusted-inventory.index', $location2)
        );

        $response->assertStatus(403);
    }

    public function test_global_admin_can_browse_any_location_inventory(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        $response = $this->actingAs($admin)->get(
            route('trusted-inventory.index', $location)
        );

        $response->assertStatus(200);
    }

    public function test_audit_log_created_when_trust_request_is_created(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Location One']);
        $location2 = Location::factory()->create(['name' => 'Location Two']);

        $location1->addUser($user, 'admin');

        $this->actingAs($user)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $trustRelationship = TrustRelationship::where('requester_location_id', $location1->id)
            ->where('requested_location_id', $location2->id)
            ->first();

        // Verify audit log entry was created
        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $trustRelationship->id,
            'type' => 'audit',
            'amount' => 0,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        // Verify description contains relevant information
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->first();
        $this->assertStringContainsString('Trust relationship requested', $auditEntry->description);
        $this->assertStringContainsString('Location One', $auditEntry->description);
        $this->assertStringContainsString('Location Two', $auditEntry->description);
    }

    public function test_audit_log_created_when_trust_request_is_approved(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Location One']);
        $location2 = Location::factory()->create(['name' => 'Location Two']);

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship), [
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        // Verify audit log entry was created
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->latest()->first();
        $this->assertNotNull($auditEntry);
        $this->assertEquals('audit', $auditEntry->type);
        $this->assertEquals(0, $auditEntry->amount);
        $this->assertEquals($user->id, $auditEntry->performed_by_user_id);
        $this->assertEquals($location2->id, $auditEntry->performed_by_location_id);

        // Verify description contains approval information
        $this->assertStringContainsString('approved', $auditEntry->description);
        $this->assertStringContainsString('ask', $auditEntry->description);
        $this->assertStringContainsString('Location One', $auditEntry->description);
    }

    public function test_audit_log_created_when_trust_request_is_rejected(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Location One']);
        $location2 = Location::factory()->create(['name' => 'Location Two']);

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $this->actingAs($user)->patch(route('trust-relationships.reject', $trustRelationship));

        // Verify audit log entry was created
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->latest()->first();
        $this->assertNotNull($auditEntry);
        $this->assertEquals('audit', $auditEntry->type);
        $this->assertEquals($user->id, $auditEntry->performed_by_user_id);
        $this->assertEquals($location2->id, $auditEntry->performed_by_location_id);

        // Verify description contains rejection information
        $this->assertStringContainsString('rejected', $auditEntry->description);
        $this->assertStringContainsString('Location One', $auditEntry->description);
    }

    public function test_audit_log_created_when_trust_relationship_is_revoked(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Location One']);
        $location2 = Location::factory()->create(['name' => 'Location Two']);

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $this->actingAs($user)->delete(route('locations.trust-relationships.destroy', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        // Verify audit log entry was created
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->latest()->first();
        $this->assertNotNull($auditEntry);
        $this->assertEquals('audit', $auditEntry->type);
        $this->assertEquals($user->id, $auditEntry->performed_by_user_id);
        $this->assertEquals($location1->id, $auditEntry->performed_by_location_id);

        // Verify description contains revocation information
        $this->assertStringContainsString('revoked', $auditEntry->description);
        $this->assertStringContainsString('Location One', $auditEntry->description);
        $this->assertStringContainsString('Location Two', $auditEntry->description);
    }

    public function test_audit_log_created_when_settings_are_updated(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'emergency_override' => false,
            'requester_charge_setting' => 'ask',
            'requester_allow_inventory_browsing' => false,
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'emergency_override' => true,
                'notes' => 'Emergency override enabled',
                'charge_setting' => 'always',
                'allow_inventory_browsing' => true,
            ]
        );

        // Verify audit log entry was created
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->latest()->first();
        $this->assertNotNull($auditEntry);
        $this->assertEquals('audit', $auditEntry->type);
        $this->assertEquals(0, $auditEntry->amount);
        $this->assertEquals($user->id, $auditEntry->performed_by_user_id);
        $this->assertEquals($location1->id, $auditEntry->performed_by_location_id);

        // Verify description contains change information
        $this->assertStringContainsString('Charge Setting', $auditEntry->description);
        $this->assertStringContainsString('Ask', $auditEntry->description);
        $this->assertStringContainsString('Always', $auditEntry->description);
    }

    public function test_audit_log_tracks_multiple_setting_changes(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'emergency_override' => false,
            'requester_charge_setting' => 'ask',
            'requester_allow_inventory_browsing' => false,
            'notes' => null,
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'emergency_override' => true,
                'notes' => 'Test notes',
                'charge_setting' => 'never',
                'allow_inventory_browsing' => true,
            ]
        );

        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->latest()->first();

        // Verify all changes are tracked in the description
        $this->assertStringContainsString('Charge Setting', $auditEntry->description);
        $this->assertStringContainsString('Allow Inventory Browsing', $auditEntry->description);
        $this->assertStringContainsString('Emergency Override', $auditEntry->description);
        $this->assertStringContainsString('Notes', $auditEntry->description);
    }

    public function test_audit_log_created_via_invitation_token(): void
    {
        $invitingUser = User::factory()->create();
        $requestingUser = User::factory()->create();
        $invitingLocation = Location::factory()->create(['name' => 'Inviting Location']);
        $requestingLocation = Location::factory()->create(['name' => 'Requesting Location']);

        $invitingLocation->addUser($invitingUser, 'admin');
        $requestingLocation->addUser($requestingUser, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $invitingLocation->id,
            'created_by_user_id' => $invitingUser->id,
        ]);

        $this->actingAs($requestingUser)->post(route('trust-invitations.request', $token->token), [
            'requesting_location_id' => $requestingLocation->id,
            'charge_setting' => 'ask',
            'allow_inventory_browsing' => false,
        ]);

        $trustRelationship = TrustRelationship::where('requester_location_id', $requestingLocation->id)
            ->where('requested_location_id', $invitingLocation->id)
            ->first();

        // Verify audit log entry was created
        $auditEntry = $trustRelationship->transactions()->where('type', 'audit')->first();
        $this->assertNotNull($auditEntry);
        $this->assertEquals('audit', $auditEntry->type);
        $this->assertEquals($requestingUser->id, $auditEntry->performed_by_user_id);
        $this->assertEquals($requestingLocation->id, $auditEntry->performed_by_location_id);

        // Verify description contains invitation token information
        $this->assertStringContainsString('invitation token', $auditEntry->description);
        $this->assertStringContainsString($token->token, $auditEntry->description);
        $this->assertStringContainsString('Requesting Location', $auditEntry->description);
        $this->assertStringContainsString('Inviting Location', $auditEntry->description);
    }

    public function test_global_admin_auto_approval_creates_two_audit_logs(): void
    {
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $location1 = Location::factory()->create(['name' => 'Location One']);
        $location2 = Location::factory()->create(['name' => 'Location Two']);

        $this->actingAs($globalAdmin)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $trustRelationship = TrustRelationship::where('requester_location_id', $location1->id)
            ->where('requested_location_id', $location2->id)
            ->first();

        // Verify two audit log entries were created (one for creation, one for auto-approval)
        $auditEntries = $trustRelationship->transactions()->where('type', 'audit')->get();
        $this->assertCount(2, $auditEntries);

        // First entry should be for creation
        $this->assertStringContainsString('requested', $auditEntries[0]->description);

        // Second entry should be for auto-approval
        $this->assertStringContainsString('auto-approved', $auditEntries[1]->description);
        $this->assertStringContainsString('system admin', $auditEntries[1]->description);
    }

    public function test_index_page_filters_out_relationships_with_deleted_partner_locations(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location3 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        // Create two trust relationships
        $trustRelationship1 = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $trustRelationship2 = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location3->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Soft delete location2
        $location2->delete();

        // Access the trust relationships index page
        $response = $this->actingAs($user)->get(route('locations.trust-relationships.index', $location1));

        // Should succeed without error
        $response->assertStatus(200);

        // Should only show the relationship with location3 (location2 is deleted)
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Index')
            ->has('relationships', 1)
            ->where('relationships.0.partner_location.id', $location3->id)
        );
    }

    public function test_show_page_returns_404_when_partner_location_is_deleted(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Soft delete the partner location
        $location2->delete();

        // Try to access the trust relationship show page
        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        // Should return 404 since partner location no longer exists
        $response->assertStatus(404);
    }

    public function test_pending_requests_filters_out_requests_with_deleted_requester_locations(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location3 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        // Create two pending trust requests to location1
        $trustRelationship1 = TrustRelationship::create([
            'requester_location_id' => $location2->id,
            'requested_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        $trustRelationship2 = TrustRelationship::create([
            'requester_location_id' => $location3->id,
            'requested_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        // Soft delete location2
        $location2->delete();

        // Access the pending requests page
        $response = $this->actingAs($user)->get(route('locations.trust-requests.pending', $location1));

        // Should succeed without error
        $response->assertStatus(200);

        // Should only show the request from location3 (location2 is deleted)
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Requests')
            ->has('pendingRequests', 1)
            ->where('pendingRequests.0.requester_location_id', $location3->id)
        );
    }

    public function test_update_charge_setting_as_requested_side(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requester_charge_setting' => 'ask',
            'requested_charge_setting' => 'ask',
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location2,
                'trustedLocation' => $location1,
            ]),
            [
                'charge_setting' => 'never',
            ]
        );

        $response->assertRedirect();
        $trustRelationship->refresh();
        $this->assertEquals('never', $trustRelationship->requested_charge_setting);
        // Requester side should remain unchanged
        $this->assertEquals('ask', $trustRelationship->requester_charge_setting);
    }

    public function test_update_allow_inventory_browsing_as_requested_side(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location2->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'requester_allow_inventory_browsing' => false,
            'requested_allow_inventory_browsing' => false,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location2,
                'trustedLocation' => $location1,
            ]),
            [
                'allow_inventory_browsing' => true,
            ]
        );

        $response->assertRedirect();
        $trustRelationship->refresh();
        $this->assertTrue($trustRelationship->requested_allow_inventory_browsing);
        // Requester side should remain unchanged
        $this->assertFalse($trustRelationship->requester_allow_inventory_browsing);
    }

    public function test_toggle_emergency_override_off(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
            'emergency_override' => true,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2,
            ]),
            [
                'emergency_override' => false,
            ]
        );

        $response->assertRedirect();
        $trustRelationship->refresh();
        $this->assertFalse($trustRelationship->emergency_override);
    }

    public function test_member_cannot_update_trust_relationship_settings(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'member');

        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2,
            ]),
            [
                'charge_setting' => 'always',
            ]
        );

        $response->assertForbidden();
    }

    public function test_inventory_manager_cannot_update_trust_relationship_settings(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'inventory_manager');

        TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2,
            ]),
            [
                'charge_setting' => 'always',
            ]
        );

        $response->assertForbidden();
    }

    // ==========================================
    // Transaction History Tests
    // ==========================================

    public function test_show_page_includes_transaction_history(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Create some transactions via logAudit
        $trustRelationship->logAudit($user, $location1, 'Trust relationship approved');
        $trustRelationship->logAudit($user, $location1, 'Settings updated');

        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->has('transactions')
            ->has('transactions.data', 2)
            ->where('transactions.total', 2)
            ->where('transactions.current_page', 1)
        );
    }

    public function test_show_page_transaction_history_persists_when_performed_by_user_is_force_deleted(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Create a transaction performed by a separate user who will be force-deleted
        $performingUser = User::factory()->create();
        $trustRelationship->logAudit($performingUser, $location1, 'Initial audit entry');

        // Force-delete the user who performed the transaction
        $performingUser->forceDelete();

        // The transaction row should still exist in the database
        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $trustRelationship->id,
            'type' => 'audit',
            'description' => 'Initial audit entry',
        ]);

        // The show page should still return the transaction (with null performed_by)
        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->has('transactions.data', 1)
            ->where('transactions.total', 1)
        );
    }

    public function test_show_page_transaction_history_persists_when_performed_by_location_is_force_deleted(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        // Create a transaction performed from a third location that will be force-deleted
        $performingUser = User::factory()->create();
        $performingLocation = Location::factory()->create();
        $trustRelationship->logAudit($performingUser, $performingLocation, 'Audit from third location');

        // Force-delete the location that performed the transaction
        $performingLocation->forceDelete();

        // The transaction row should still exist in the database
        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $trustRelationship->id,
            'type' => 'audit',
            'description' => 'Audit from third location',
        ]);

        // The show page should still return the transaction (with null performed_by_location)
        $response = $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Trust/Show')
            ->has('transactions.data', 1)
            ->where('transactions.total', 1)
        );
    }
}
