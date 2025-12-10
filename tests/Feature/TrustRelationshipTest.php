<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustAccount;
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

        // Check that trust accounts were created
        $this->assertDatabaseHas('trust_accounts', [
            'location_id' => $location1->id,
            'trusted_location_id' => $location2->id,
        ]);
        $this->assertDatabaseHas('trust_accounts', [
            'location_id' => $location2->id,
            'trusted_location_id' => $location1->id,
        ]);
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

    public function test_user_can_credit_trust_account(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'owner');

        $trustAccount = TrustAccount::create([
            'location_id' => $location1->id,
            'trusted_location_id' => $location2->id,
            'balance' => 0,
        ]);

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
        $trustAccount->refresh();
        $this->assertEquals(100.50, $trustAccount->balance);
        $this->assertDatabaseHas('trust_account_transactions', [
            'trust_account_id' => $trustAccount->id,
            'amount' => 100.50,
            'type' => 'credit',
            'description' => 'Initial credit',
        ]);
    }

    public function test_user_can_debit_trust_account(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'owner');

        $trustAccount = TrustAccount::create([
            'location_id' => $location1->id,
            'trusted_location_id' => $location2->id,
            'balance' => 100,
        ]);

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
        $trustAccount->refresh();
        $this->assertEquals(74.25, $trustAccount->balance);
        $this->assertDatabaseHas('trust_account_transactions', [
            'trust_account_id' => $trustAccount->id,
            'amount' => 25.75,
            'type' => 'debit',
            'description' => 'Debit for transfer',
        ]);
    }

    public function test_user_can_update_trust_account_settings(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $location1->addUser($user, 'owner');

        $trustAccount = TrustAccount::create([
            'location_id' => $location1->id,
            'trusted_location_id' => $location2->id,
            'balance' => 0,
            'emergency_override' => false,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [
                'location' => $location1,
                'trustedLocation' => $location2
            ]),
            [
                'emergency_override' => true,
                'notes' => 'Emergency override enabled for testing',
            ]
        );

        $response->assertRedirect();
        $trustAccount->refresh();
        $this->assertTrue($trustAccount->emergency_override);
        $this->assertEquals('Emergency override enabled for testing', $trustAccount->notes);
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

        // Trust accounts should be created automatically
        $this->assertDatabaseHas('trust_accounts', [
            'location_id' => $location1->id,
            'trusted_location_id' => $location2->id,
        ]);
        $this->assertDatabaseHas('trust_accounts', [
            'location_id' => $location2->id,
            'trusted_location_id' => $location1->id,
        ]);
    }
}
