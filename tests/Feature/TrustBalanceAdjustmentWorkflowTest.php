<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentApprovedNotification;
use App\Notifications\TrustBalanceAdjustmentRejectedNotification;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrustBalanceAdjustmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_request_credit_adjustment(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');

        // Add a manager to location2 to receive notifications
        $location2Manager = User::factory()->create();
        $location2->addUser($location2Manager, 'inventory_manager');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location1, $location2]),
            [
                'amount' => 100.00,
                'description' => 'Test credit request',
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'status' => 'pending',
            'requested_by_location_id' => $location1->id,
        ]);

        // Verify notification was sent to location2 managers
        $location2Managers = $location2->users()->wherePivotIn('role', ['admin', 'inventory_manager'])->get();
        Notification::assertSentTo($location2Managers, TrustBalanceAdjustmentRequestNotification::class);
    }

    public function test_user_can_request_debit_adjustment(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location1, $location2]),
            [
                'amount' => 50.00,
                'description' => 'Test debit request',
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'status' => 'pending',
        ]);
    }

    public function test_counterparty_can_approve_credit_request(): void
    {
        Notification::fake();

        $requester = User::factory()->create();
        $approver = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location2->addUser($approver, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($approver)->post(
            route('locations.trust-balance-adjustment-requests.approve', [$location2, $request])
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'status' => 'approved',
            'responded_by_user_id' => $approver->id,
        ]);

        // Verify balance was updated
        $relationship->refresh();
        $this->assertEquals(100.00, $relationship->balance);

        // Verify notification was sent to requester
        Notification::assertSentTo($requester, TrustBalanceAdjustmentApprovedNotification::class);
    }

    public function test_counterparty_can_reject_request(): void
    {
        Notification::fake();

        $requester = User::factory()->create();
        $rejector = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location2->addUser($rejector, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'description' => 'Test debit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($rejector)->post(
            route('locations.trust-balance-adjustment-requests.reject', [$location2, $request])
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'status' => 'rejected',
            'responded_by_user_id' => $rejector->id,
        ]);

        // Verify balance was NOT updated
        $relationship->refresh();
        $this->assertEquals(100.00, $relationship->balance);

        // Verify notification was sent to requester
        Notification::assertSentTo($requester, TrustBalanceAdjustmentRejectedNotification::class);
    }

    public function test_non_counterparty_cannot_approve_request(): void
    {
        $requester = User::factory()->create();
        $otherUser = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location3 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location3->addUser($otherUser, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        // Try to approve from location3 (not involved in the relationship)
        $response = $this->actingAs($otherUser)->post(
            route('locations.trust-balance-adjustment-requests.approve', [$location3, $request])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors();

        // Verify request is still pending
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'status' => 'pending',
        ]);
    }

    public function test_requester_cannot_approve_own_request(): void
    {
        $requester = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        // Try to approve own request
        $response = $this->actingAs($requester)->post(
            route('locations.trust-balance-adjustment-requests.approve', [$location1, $request])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors();

        // Verify request is still pending
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'status' => 'pending',
        ]);
    }

    public function test_cannot_approve_already_processed_request(): void
    {
        $requester = User::factory()->create();
        $approver = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location2->addUser($approver, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        // Approve once
        $this->actingAs($approver)->post(
            route('locations.trust-balance-adjustment-requests.approve', [$location2, $request])
        );

        // Try to approve again
        $response = $this->actingAs($approver)->post(
            route('locations.trust-balance-adjustment-requests.approve', [$location2, $request])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors();
    }

    public function test_a_second_approval_in_flight_does_not_apply_the_adjustment_twice(): void
    {
        $requester = User::factory()->create();
        $approver = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location2->addUser($approver, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        // A second request read the adjustment while it was still pending.
        $stale = TrustBalanceAdjustmentRequest::findOrFail($request->id);

        $request->approve($approver);

        $refused = null;
        try {
            $stale->approve($approver);
        } catch (\Exception $e) {
            $refused = $e->getMessage();
        }
        $this->assertSame('This request has already been processed.', $refused, 'A second approval of the same request should be refused.');

        $this->assertEquals(100.00, $relationship->fresh()->balance);
        $this->assertSame(1, $relationship->transactions()->count());
    }

    public function test_a_rejection_in_flight_does_not_undo_an_approval(): void
    {
        $requester = User::factory()->create();
        $approver = User::factory()->create();
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $location1->addUser($requester, 'admin');
        $location2->addUser($approver, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location1->id,
            'requested_location_id' => $location2->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $requester->id,
            'requested_by_location_id' => $location1->id,
            'status' => 'pending',
        ]);

        $stale = TrustBalanceAdjustmentRequest::findOrFail($request->id);

        $request->approve($approver);

        $refused = null;
        try {
            $stale->reject($approver);
        } catch (\Exception $e) {
            $refused = $e->getMessage();
        }
        $this->assertSame('This request has already been processed.', $refused, 'Rejecting an approved request should be refused.');

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertEquals(100.00, $relationship->fresh()->balance);
    }
}
