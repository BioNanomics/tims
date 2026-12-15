<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\Location;
use App\Models\LocationContact;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\Csv\Reader;
use Tests\TestCase;

class TrustRelationshipTest extends TestCase
{
    use RefreshDatabase;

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
            route('locations.trust-balance-adjustment-requests.request-credit', [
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
            route('locations.trust-balance-adjustment-requests.request-debit', [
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
            route('locations.trust-balance-adjustment-requests.request-credit', [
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
            route('locations.trust-balance-adjustment-requests.request-credit', [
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

    /**
     * Build an approved relationship where $user is an admin of the requester side,
     * with $count transactions all written in the same second.
     *
     * @return array{0: User, 1: Location, 2: Location, 3: TrustRelationship}
     */
    private function relationshipWithHistory(int $count = 1): array
    {
        $user = User::factory()->create();
        $requester = Location::factory()->create();
        $requested = Location::factory()->create();
        $requester->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $requester->id,
            'requested_location_id' => $requested->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $this->travelTo(now()->startOfSecond());
        for ($i = 0; $i < $count; $i++) {
            $trustRelationship->transactions()->create([
                'amount' => 10,
                'type' => 'credit',
                'balance_after' => 10 * ($i + 1),
                'description' => "Transaction {$i}",
                'performed_by_user_id' => $user->id,
                'performed_by_location_id' => $requester->id,
            ]);
        }
        $this->travelBack();

        return [$user, $requester, $requested, $trustRelationship];
    }

    private function getTrustShow(User $user, Location $location, TrustRelationship $trustRelationship, int $page = 1)
    {
        return $this->actingAs($user)->get(route('locations.trust-relationships.show', [
            'location' => $location,
            'trustRelationship' => $trustRelationship,
            'page' => $page,
        ]));
    }

    public function test_show_page_orders_same_second_history_newest_first_without_repeating_rows(): void
    {
        [$user, $requester, , $trustRelationship] = $this->relationshipWithHistory(25);
        $ids = $trustRelationship->transactions()->orderByDesc('id')->pluck('id')->all();

        $pageIds = [];
        foreach ([1, 2] as $page) {
            $response = $this->getTrustShow($user, $requester, $trustRelationship, $page)
                ->assertInertia(fn ($inertia) => $inertia
                    ->component('Locations/Trust/Show')
                    ->where('transactions.current_page', $page)
                    ->where('transactions.last_page', 2)
                    ->where('transactions.total', 25)
                );

            array_push($pageIds, ...array_column($response->inertiaProps('transactions.data'), 'id'));
        }

        $this->assertSame($ids, $pageIds);
    }

    public function test_show_page_and_csv_break_same_second_ties_by_id(): void
    {
        // SQLite happens to return same-second rows in id order anyway, so assert the
        // ORDER BY itself: MariaDB gives no tie order without the id tiebreaker.
        [$user, $requester, , $trustRelationship] = $this->relationshipWithHistory();

        $orderBys = [];
        DB::listen(function ($query) use (&$orderBys) {
            if (str_contains($query->sql, 'from "trust_relationship_transactions"') && str_contains($query->sql, 'order by')) {
                $orderBys[] = substr($query->sql, strpos($query->sql, 'order by'));
            }
        });

        $this->getTrustShow($user, $requester, $trustRelationship)->assertOk();
        $this->actingAs($user)
            ->get(route('locations.trust-relationships.export-csv', [$requester, $trustRelationship]))
            ->streamedContent();

        $this->assertCount(2, $orderBys);
        $this->assertStringStartsWith('order by "created_at" desc, "id" desc', $orderBys[0]);
        $this->assertStringStartsWith('order by "created_at" asc, "id" asc', $orderBys[1]);
    }

    public function test_history_and_csv_report_type_and_balance_after_from_the_viewing_locations_side(): void
    {
        [$user, $requester, $requested, $trustRelationship] = $this->relationshipWithHistory(0);
        $requested->update(['allow_negative_trust_balance' => true]);
        $requestedUser = User::factory()->create();
        $requested->addUser($requestedUser, 'admin');

        $transfer = Transfer::create([
            'source_location_id' => $requested->id,
            'destination_location_id' => $requester->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 1,
            'quantity_approved' => 1,
            'status' => 'completed',
        ]);

        // Stored balances are from the requester's side: 0 -> 10 -> 14 -> 11.
        $requesterCredit = $trustRelationship->credit(10, $user, $requester, 'Requester credit');
        $partnerDebit = $trustRelationship->debit(4, $requestedUser, $requested, 'Partner debit');
        $partnerCharge = $trustRelationship->credit(3, $requestedUser, $requested, 'Partner charge', $transfer);

        // [type, balance_after] per transaction, for each viewing side.
        $expected = [
            [$requester, $user, [
                $requesterCredit->id => ['credit', '10.00'],
                $partnerDebit->id => ['credit', '14.00'],
                $partnerCharge->id => ['transfer_charge', '11.00'],
            ]],
            [$requested, $requestedUser, [
                $requesterCredit->id => ['debit', '-10.00'],
                $partnerDebit->id => ['debit', '-14.00'],
                $partnerCharge->id => ['transfer_charge', '-11.00'],
            ]],
        ];

        foreach ($expected as [$viewerLocation, $viewer, $rows]) {
            $history = collect($this->getTrustShow($viewer, $viewerLocation, $trustRelationship)
                ->inertiaProps('transactions.data'))->keyBy('id');

            $csv = collect(explode("\n", $this->actingAs($viewer)
                ->get(route('locations.trust-relationships.export-csv', [$viewerLocation, $trustRelationship]))
                ->streamedContent()))->map(fn ($line) => str_getcsv($line))->keyBy(0);

            foreach ($rows as $id => [$type, $balanceAfter]) {
                $this->assertSame([$type, $balanceAfter], [$history[$id]['type'], $history[$id]['balance_after']], "history row {$id} for location {$viewerLocation->id}");
                if ($type !== 'transfer_charge') {
                    $this->assertSame(ucfirst($type), $csv[$id][3], "CSV row {$id} for location {$viewerLocation->id}");
                }
            }
        }
    }

    public function test_show_page_pending_incoming_requests_only_expose_partner_names(): void
    {
        [$user, $requester, $requested, $trustRelationship] = $this->relationshipWithHistory(0);
        $partnerUser = User::factory()->create();
        $requested->addUser($partnerUser, 'admin');

        TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => 25,
            'type' => 'credit',
            'description' => 'Partner request',
            'requested_by_user_id' => $partnerUser->id,
            'requested_by_location_id' => $requested->id,
            'status' => 'pending',
        ]);

        $this->getTrustShow($user, $requester, $trustRelationship)
            ->assertInertia(fn ($page) => $page
                ->has('pendingIncomingRequests', 1)
                ->where('pendingIncomingRequests.0.requested_by_user', fn ($u) => collect($u)->toArray() === ['id' => $partnerUser->id, 'name' => $partnerUser->name])
                ->where('pendingIncomingRequests.0.requested_by_location', fn ($l) => collect($l)->toArray() === ['id' => $requested->id, 'name' => $requested->name])
                ->missing('pendingIncomingRequests.0.trust_relationship'));
    }

    public function test_incoming_request_card_notification_and_resulting_history_agree_on_type(): void
    {
        // The partner (requested side) asks for a credit: approving it lowers the requester's balance.
        [$user, $requester, $requested, $trustRelationship] = $this->relationshipWithHistory(0);
        $partnerUser = User::factory()->create();
        $requested->addUser($partnerUser, 'admin');

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'amount' => 25,
            'type' => 'credit',
            'description' => 'Partner request',
            'requested_by_user_id' => $partnerUser->id,
            'requested_by_location_id' => $requested->id,
            'status' => 'pending',
        ]);

        $this->assertSame('credit', $request->typeForLocation($requested->id));
        $this->assertSame('debit', $request->typeForLocation($requester->id));

        $this->getTrustShow($user, $requester, $trustRelationship)
            ->assertInertia(fn ($page) => $page->where('pendingIncomingRequests.0.type', 'debit'));

        $notification = new TrustBalanceAdjustmentRequestNotification($request);
        $data = $notification->toArray($user);
        $this->assertSame('debit', $data['adjustment_type']);
        $this->assertStringContainsString('Debit of $25.00 for you', $data['message']);
        $mail = implode("\n", $notification->toMail($user)->introLines);
        $this->assertStringContainsString("would lower your balance with {$requested->name} by \$25.00", $mail);
        $this->assertStringContainsString('Type (for you): Debit', $mail);

        $request->approve($user);

        $this->getTrustShow($user, $requester, $trustRelationship)
            ->assertInertia(fn ($page) => $page->where('transactions.data.0.type', 'debit'));
    }

    public function test_csv_export_keeps_the_name_of_a_deleted_user(): void
    {
        [$user, $requester, , $trustRelationship] = $this->relationshipWithHistory();
        $viewer = User::factory()->create();
        $requester->addUser($viewer, 'admin');
        $user->delete();

        $csv = $this->actingAs($viewer)
            ->get(route('locations.trust-relationships.export-csv', [$requester, $trustRelationship]))
            ->streamedContent();

        $this->assertStringContainsString($user->name, $csv);
    }

    public function test_show_page_history_only_exposes_fields_the_page_renders(): void
    {
        [$user, $requester, $requested, $trustRelationship] = $this->relationshipWithHistory(0);

        $transfer = Transfer::create([
            'source_location_id' => $requester->id,
            'destination_location_id' => $requested->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 1,
            'quantity_approved' => 1,
            'status' => 'completed',
        ]);

        $trustRelationship->transactions()->create([
            'amount' => 15.5,
            'type' => 'transfer_charge',
            'balance_after' => 15.5,
            'description' => 'Transfer charge',
            'transfer_id' => $transfer->id,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $requester->id,
        ]);

        $this->getTrustShow($user, $requester, $trustRelationship)
            ->assertInertia(fn ($page) => $page
                ->has('transactions.data', 1)
                ->where('transactions.data.0', function ($row) use ($user, $requester, $transfer) {
                    $row = collect($row)->toArray();

                    return array_keys($row) === ['id', 'amount', 'type', 'description', 'balance_after', 'created_at', 'performed_by', 'performed_by_location', 'transfer']
                        && $row['performed_by'] === ['id' => $user->id, 'name' => $user->name]
                        && $row['performed_by_location'] === ['id' => $requester->id, 'name' => $requester->name]
                        && $row['transfer'] === ['id' => $transfer->id];
                })
            );
    }

    public function test_show_page_history_keeps_the_name_of_a_deleted_user(): void
    {
        [$user, $requester, , $trustRelationship] = $this->relationshipWithHistory();
        $viewer = User::factory()->create();
        $requester->addUser($viewer, 'admin');
        $user->delete();

        $this->getTrustShow($viewer, $requester, $trustRelationship)
            ->assertInertia(fn ($page) => $page->where('transactions.data.0.performed_by.name', $user->name));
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

    // ==========================================
    // CSV Export Tests (exportCsv)
    // ==========================================

    public function test_admin_can_export_csv_as_requester(): void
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

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $response->assertOk();
        $response->assertDownload();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_admin_can_export_csv_as_requested(): void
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
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location2, $trustRelationship])
        );

        $response->assertOk();
        $response->assertDownload();
    }

    public function test_csv_export_filename_contains_partner_slug_and_date(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create(['name' => 'Alpha Lab']);
        $location2 = Location::factory()->create(['name' => 'Beta Lab']);
        $location1->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $expectedFilename = 'trust-transactions-beta-lab-' . now()->format('Y-m-d') . '.csv';
        $response->assertDownload($expectedFilename);
    }

    public function test_csv_export_has_correct_column_headers(): void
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

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $content = $response->streamedContent();
        $withoutBom = ltrim($content, "\xEF\xBB\xBF");
        $firstLine = explode("\n", $withoutBom)[0];
        $headers = str_getcsv($firstLine);

        $this->assertContains('Transfer #', $headers);
        $this->assertContains('Date', $headers);
        $this->assertContains('Type', $headers);
        $this->assertContains('Item Name', $headers);
        $this->assertContains('Quantity', $headers);
        $this->assertContains('Unit Price', $headers);
        $this->assertContains('Total', $headers);
        $this->assertContains('Sender Item Categories', $headers);
        $this->assertContains('Receiver Item Categories', $headers);
        $this->assertContains('Performed By', $headers);
        $this->assertContains('Performed By Location', $headers);
    }

    public function test_csv_export_includes_credit_transaction_as_single_row(): void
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

        $trustRelationship->transactions()->create([
            'amount' => 150.75,
            'type' => 'credit',
            'balance_after' => 150.75,
            'description' => 'Manual top-up',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $content = $response->streamedContent();
        $this->assertStringContainsString('150.75', $content);
        $this->assertStringContainsString('Credit', $content);
        $this->assertStringContainsString('Manual top-up', $content);
        $this->assertStringContainsString($user->name, $content);
        $this->assertStringContainsString($location1->name, $content);

        // Should be exactly one data row (header + 1 row)
        $withoutBom = ltrim($content, "\xEF\xBB\xBF");
        $dataRows = array_filter(explode("\n", trim($withoutBom)));
        $this->assertCount(2, $dataRows); // 1 header + 1 data row
    }

    public function test_csv_export_expands_transfer_charge_one_row_per_item(): void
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

        $item1 = Item::factory()->create(['location_id' => $location1->id, 'name' => 'Drill Bit Set', 'price' => 45.00]);
        $item2 = Item::factory()->create(['location_id' => $location1->id, 'name' => 'Safety Goggles', 'price' => 12.50]);

        $transfer = Transfer::create([
            'source_location_id' => $location1->id,
            'destination_location_id' => $location2->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'status' => 'completed',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'source_item_name' => $item1->name,
            'quantity' => 2,
            'quantity_approved' => 2,
            'transfer_type' => 'permanent',
            'merged' => false,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'source_item_name' => $item2->name,
            'quantity' => 1,
            'quantity_approved' => 1,
            'transfer_type' => 'permanent',
            'merged' => false,
        ]);

        $trustRelationship->transactions()->create([
            'amount' => 102.50,
            'type' => 'transfer_charge',
            'balance_after' => 102.50,
            'description' => 'Transfer charge',
            'transfer_id' => $transfer->id,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $rows = $this->parseCsvExport($response);

        $this->assertCount(2, $rows);
        $this->assertSame(['Drill Bit Set', 'Safety Goggles'], array_column($rows, 'Item Name'));
        // Per-line totals: 2 * 45.00 = 90.00, 1 * 12.50 = 12.50
        $this->assertSame(['90.00', '12.50'], array_column($rows, 'Total'));
        $this->assertSame(['45.00', '12.50'], array_column($rows, 'Unit Price'));

        // Transfer-level fields are repeated on every line, using the transfer ID (not the transaction ID).
        foreach ($rows as $row) {
            $this->assertSame((string) $transfer->id, $row['Transfer #']);
            $this->assertNotSame('', $row['Date']);
            $this->assertSame('Transfer Charge', $row['Type']);
            $this->assertSame($user->name, $row['Performed By']);
            $this->assertSame($location1->name, $row['Performed By Location']);
        }
    }

    public function test_csv_export_line_totals_sum_to_amount_actually_charged(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Drill Bit Set', 'price' => 45.00, 'quantity' => 2],
            ['name' => 'Safety Goggles', 'price' => 12.50, 'quantity' => 1],
        ], chargedAmount: 50.00); // price override: items are worth 102.50

        // Changing a price after the fact must not change what the export says was charged.
        Item::where('name', 'Drill Bit Set')->update(['price' => 60.00]);

        $rows = $this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        ));

        $this->assertCount(2, $rows);
        $this->assertEqualsWithDelta(50.00, array_sum(array_map('floatval', array_column($rows, 'Total'))), 0.001);
    }

    public function test_csv_export_uses_unit_price_recorded_at_charge_time(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Drill Bit Set', 'price' => 45.00, 'quantity' => 2, 'charged_unit_price' => 45.00],
            ['name' => 'Safety Goggles', 'price' => 12.50, 'quantity' => 1, 'charged_unit_price' => 12.50],
        ], chargedAmount: 102.50);

        $export = fn () => collect($this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        )))->keyBy('Item Name');

        $before = $export();

        // A later price change must not move the split between lines or the Unit Price.
        Item::where('name', 'Drill Bit Set')->update(['price' => 200.00]);
        $after = $export();

        $this->assertSame('90.00', $after['Drill Bit Set']['Total']);
        $this->assertSame('12.50', $after['Safety Goggles']['Total']);
        $this->assertSame('45.00', $after['Drill Bit Set']['Unit Price']);
        $this->assertEquals($before->all(), $after->all());
    }

    public function test_csv_export_falls_back_to_current_price_for_transfers_without_recorded_prices(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Drill Bit Set', 'price' => 45.00, 'quantity' => 2],
            ['name' => 'Safety Goggles', 'price' => 10.00, 'quantity' => 1],
        ], chargedAmount: 100.00);

        $rows = collect($this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        )))->keyBy('Item Name');

        $this->assertSame('45.00', $rows['Drill Bit Set']['Unit Price']);
        $this->assertSame('90.00', $rows['Drill Bit Set']['Total']);
        $this->assertSame('10.00', $rows['Safety Goggles']['Total']);
    }

    public function test_csv_export_skips_lines_with_zero_approved_quantity(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Drill Bit Set', 'price' => 45.00, 'quantity' => 2],
            ['name' => 'Rejected Widget', 'price' => 10.00, 'quantity' => 3, 'quantity_approved' => 0],
        ], chargedAmount: 90.00);

        $rows = $this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        ));

        $this->assertSame(['Drill Bit Set'], array_column($rows, 'Item Name'));
        $this->assertSame(['90.00'], array_column($rows, 'Total'));
    }

    public function test_csv_export_keeps_transfer_charge_without_line_items(): void
    {
        [$user, $location1, $trustRelationship, $transfer] = $this->createCsvExportTransfer([], chargedAmount: 40.00);

        $rows = $this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        ));

        $this->assertCount(1, $rows);
        $this->assertSame((string) $transfer->id, $rows[0]['Transfer #']);
        $this->assertSame('Transfer Charge', $rows[0]['Type']);
        $this->assertSame('40.00', $rows[0]['Total']);
    }

    public function test_csv_export_leaves_transfer_number_blank_for_non_transfer_rows(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Drill Bit Set', 'price' => 45.00, 'quantity' => 2],
        ], chargedAmount: 90.00);

        $trustRelationship->transactions()->create([
            'amount' => 25.00,
            'type' => 'credit',
            'balance_after' => 115.00,
            'description' => 'Manual top-up',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        $rows = $this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        ));

        $credit = collect($rows)->firstWhere('Type', 'Credit');
        $this->assertNotNull($credit);
        $this->assertSame('', $credit['Transfer #']);
        $this->assertSame('25.00', $credit['Total']);

        // Every row keeps its transaction ID, so identical manual credits can be told apart.
        $creditTransaction = $trustRelationship->transactions()->where('type', 'credit')->first();
        $this->assertSame((string) $creditTransaction->id, $credit['Transaction ID']);
    }

    public function test_csv_export_gives_loan_lines_no_share_of_the_charge(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Sold Part', 'price' => 10.00, 'quantity' => 2],
            ['name' => 'Loaned Tool', 'price' => 30.00, 'quantity' => 1, 'transfer_type' => 'loan'],
        ], chargedAmount: 20.00);

        $rows = collect($this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        )))->keyBy('Item Name');

        $this->assertSame('20.00', $rows['Sold Part']['Total']);
        $this->assertSame('0.00', $rows['Loaned Tool']['Total']);
        $this->assertSame('30.00', $rows['Loaned Tool']['Unit Price']);
    }

    public function test_csv_export_splits_odd_cents_without_negative_lines(): void
    {
        [$user, $location1, $trustRelationship] = $this->createCsvExportTransfer([
            ['name' => 'Part A', 'price' => 5.00, 'quantity' => 1],
            ['name' => 'Part B', 'price' => 5.00, 'quantity' => 1],
            ['name' => 'Free Sticker', 'price' => 0.00, 'quantity' => 1],
        ], chargedAmount: 10.01);

        $rows = collect($this->parseCsvExport($this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        )))->keyBy('Item Name');

        $this->assertSame('0.00', $rows['Free Sticker']['Total']);
        $this->assertEqualsCanonicalizing(['5.01', '5.00'], [$rows['Part A']['Total'], $rows['Part B']['Total']]);
        // Unit Price is the item's price, not the line's share of the charge.
        $this->assertSame('5.00', $rows['Part A']['Unit Price']);
        $this->assertSame('5.00', $rows['Part B']['Unit Price']);
    }

    /**
     * Create an approved trust relationship with one completed transfer and a transfer_charge
     * transaction for it.
     *
     * @param  array<int, array{name: string, price: float, quantity: int, quantity_approved?: int, transfer_type?: string, charged_unit_price?: float}>  $lines
     * @return array{0: User, 1: Location, 2: TrustRelationship, 3: Transfer}
     */
    private function createCsvExportTransfer(array $lines, float $chargedAmount): array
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

        $transfer = Transfer::create([
            'source_location_id' => $location1->id,
            'destination_location_id' => $location2->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 1,
            'quantity_approved' => 1,
            'status' => 'completed',
        ]);

        foreach ($lines as $line) {
            $item = Item::factory()->create([
                'location_id' => $location1->id,
                'name' => $line['name'],
                'price' => $line['price'],
            ]);

            TransferItem::create([
                'transfer_id' => $transfer->id,
                'source_item_id' => $item->id,
                'source_item_name' => $item->name,
                'quantity' => $line['quantity'],
                'quantity_approved' => $line['quantity_approved'] ?? $line['quantity'],
                'transfer_type' => $line['transfer_type'] ?? 'permanent',
                'charged_unit_price' => $line['charged_unit_price'] ?? null,
                'merged' => false,
            ]);
        }

        $trustRelationship->transactions()->create([
            'amount' => $chargedAmount,
            'type' => 'transfer_charge',
            'balance_after' => $chargedAmount,
            'description' => 'Transfer charge',
            'transfer_id' => $transfer->id,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        return [$user, $location1, $trustRelationship, $transfer];
    }

    /**
     * Parse a CSV export response into rows keyed by header name.
     *
     * @return array<int, array<string, string>>
     */
    private function parseCsvExport(TestResponse $response): array
    {
        $reader = Reader::createFromString($response->streamedContent());
        $reader->setHeaderOffset(0);

        return array_values(iterator_to_array($reader->getRecords()));
    }

    public function test_csv_export_sender_and_receiver_categories_are_independent(): void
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

        // Sender category belongs to location1
        $senderCategory = Category::create([
            'name' => 'Lab Equipment',
            'location_id' => $location1->id,
        ]);

        // Receiver category belongs to location2 (different name)
        $receiverCategory = Category::create([
            'name' => 'Borrowed Goods',
            'location_id' => $location2->id,
        ]);

        $sourceItem = Item::factory()->create(['location_id' => $location1->id, 'name' => 'Pipette', 'price' => 20.00]);
        $sourceItem->categories()->attach($senderCategory->id);

        $destinationItem = Item::factory()->create(['location_id' => $location2->id, 'name' => 'Pipette', 'price' => 20.00]);
        $destinationItem->categories()->attach($receiverCategory->id);

        $transfer = Transfer::create([
            'source_location_id' => $location1->id,
            'destination_location_id' => $location2->id,
            'requested_by_user_id' => $user->id,
            'quantity_requested' => 1,
            'quantity_approved' => 1,
            'status' => 'completed',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'source_item_name' => $sourceItem->name,
            'quantity' => 1,
            'quantity_approved' => 1,
            'transfer_type' => 'permanent',
            'merged' => false,
        ]);

        $trustRelationship->transactions()->create([
            'amount' => 20.00,
            'type' => 'transfer_charge',
            'balance_after' => 20.00,
            'description' => 'Transfer charge',
            'transfer_id' => $transfer->id,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location1->id,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $rows = $this->parseCsvExport($response);

        $this->assertCount(1, $rows);
        $this->assertSame('Lab Equipment', $rows[0]['Sender Item Categories']);
        $this->assertSame('Borrowed Goods', $rows[0]['Receiver Item Categories']);
    }

    public function test_member_cannot_export_csv(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'member');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $response->assertForbidden();
    }

    public function test_unrelated_location_cannot_export_csv(): void
    {
        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location3 = Location::factory()->create();
        $location3->addUser($user, 'admin');

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->get(
            route('locations.trust-relationships.export-csv', [$location3, $trustRelationship])
        );

        $response->assertForbidden();
    }

    public function test_unauthenticated_user_cannot_export_csv(): void
    {
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->get(
            route('locations.trust-relationships.export-csv', [$location1, $trustRelationship])
        );

        $response->assertRedirect(route('login'));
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
}
