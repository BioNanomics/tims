<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationContact;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'owner');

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

        $location2->addUser($user, 'owner');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship));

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

        $location2->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 100,
        ]);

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

        $location1->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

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

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship));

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

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship));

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

    public function test_admin_cannot_create_trust_request(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(route('locations.trust-requests.store', $location1), [
            'requested_location_id' => $location2->id,
        ]);

        $response->assertForbidden();
    }

    public function test_admin_cannot_approve_trust_request(): void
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

        $response = $this->actingAs($user)->patch(route('trust-relationships.approve', $trustRelationship));

        $response->assertForbidden();
    }

    public function test_admin_cannot_reject_trust_request(): void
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

        $response->assertForbidden();
    }

    public function test_admin_cannot_revoke_trust_relationship(): void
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

        $response = $this->actingAs($user)->delete(route('locations.trust-relationships.destroy', [
            'location' => $location1,
            'trustRelationship' => $trustRelationship,
        ]));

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

        $location1->addUser($user, 'owner');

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

        $location2->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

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

        $location1->addUser($user, 'owner');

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
}
