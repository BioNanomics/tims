<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustBalanceAdjustmentRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_credit_adjustment_request(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit request',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'status' => 'pending',
        ]);
    }

    public function test_can_create_debit_adjustment_request(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'description' => 'Test debit request',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'id' => $request->id,
            'type' => 'debit',
            'amount' => 50.00,
        ]);
    }

    public function test_approve_credit_request_increases_balance(): void
    {
        $user = User::factory()->create();
        $approver = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $request->approve($approver);

        $relationship->refresh();
        $this->assertEquals(100.00, $relationship->balance);
        $this->assertEquals('approved', $request->fresh()->status);
        $this->assertEquals($approver->id, $request->fresh()->responded_by_user_id);
        $this->assertNotNull($request->fresh()->responded_at);
    }

    public function test_approve_credit_request_from_requested_location_increases_balance(): void
    {
        $user = User::factory()->create();
        $approver = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit from requested location',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requested_location_id,
            'status' => 'pending',
        ]);

        $request->approve($approver);

        $relationship->refresh();
        $this->assertEquals(100.00, $relationship->balance);
        $this->assertEquals('approved', $request->fresh()->status);
    }

    public function test_approve_debit_request_decreases_balance(): void
    {
        $user = User::factory()->create();
        $approver = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'description' => 'Test debit',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $request->approve($approver);

        $relationship->refresh();
        $this->assertEquals(50.00, $relationship->balance);
        $this->assertEquals('approved', $request->fresh()->status);
    }

    public function test_approve_debit_request_from_requested_location_decreases_balance(): void
    {
        $user = User::factory()->create();
        $approver = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'description' => 'Test debit from requested location',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requested_location_id,
            'status' => 'pending',
        ]);

        $request->approve($approver);

        $relationship->refresh();
        $this->assertEquals(50.00, $relationship->balance);
        $this->assertEquals('approved', $request->fresh()->status);
    }

    public function test_reject_request_does_not_change_balance(): void
    {
        $user = User::factory()->create();
        $rejector = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'debit',
            'description' => 'Test debit',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $request->reject($rejector);

        $relationship->refresh();
        $this->assertEquals(100.00, $relationship->balance); // Balance unchanged
        $this->assertEquals('rejected', $request->fresh()->status);
        $this->assertEquals($rejector->id, $request->fresh()->responded_by_user_id);
        $this->assertNotNull($request->fresh()->responded_at);
    }

    public function test_cannot_approve_already_processed_request(): void
    {
        $user = User::factory()->create();
        $approver = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        // Approve once
        $request->approve($approver);

        // Try to approve again
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('This request has already been processed.');
        $request->approve($approver);
    }

    public function test_cannot_reject_already_processed_request(): void
    {
        $user = User::factory()->create();
        $rejector = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'balance' => 0,
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test credit',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        // Reject once
        $request->reject($rejector);

        // Try to reject again
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('This request has already been processed.');
        $request->reject($rejector);
    }

    public function test_get_counterparty_location_when_requested_by_requester(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requester_location_id,
            'status' => 'pending',
        ]);

        $counterparty = $request->getCounterpartyLocation();
        $this->assertEquals($relationship->requested_location_id, $counterparty->id);
    }

    public function test_get_counterparty_location_when_requested_by_requested(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => 'credit',
            'description' => 'Test',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $relationship->requested_location_id,
            'status' => 'pending',
        ]);

        $counterparty = $request->getCounterpartyLocation();
        $this->assertEquals($relationship->requester_location_id, $counterparty->id);
    }

    public function test_is_credit_returns_true_for_credit_type(): void
    {
        $request = TrustBalanceAdjustmentRequest::factory()->create(['type' => 'credit']);
        $this->assertTrue($request->isCredit());
        $this->assertFalse($request->isDebit());
    }

    public function test_is_debit_returns_true_for_debit_type(): void
    {
        $request = TrustBalanceAdjustmentRequest::factory()->create(['type' => 'debit']);
        $this->assertTrue($request->isDebit());
        $this->assertFalse($request->isCredit());
    }

    public function test_pending_scope_returns_only_pending_requests(): void
    {
        $relationship = TrustRelationship::factory()->create(['status' => 'approved']);

        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'pending'
        ]);
        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'approved'
        ]);
        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'rejected'
        ]);

        $pending = TrustBalanceAdjustmentRequest::pending()->get();
        $this->assertCount(1, $pending);
        $this->assertEquals('pending', $pending->first()->status);
    }

    public function test_approved_scope_returns_only_approved_requests(): void
    {
        $relationship = TrustRelationship::factory()->create(['status' => 'approved']);

        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'pending'
        ]);
        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'approved'
        ]);

        $approved = TrustBalanceAdjustmentRequest::approved()->get();
        $this->assertCount(1, $approved);
        $this->assertEquals('approved', $approved->first()->status);
    }

    public function test_rejected_scope_returns_only_rejected_requests(): void
    {
        $relationship = TrustRelationship::factory()->create(['status' => 'approved']);

        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'pending'
        ]);
        TrustBalanceAdjustmentRequest::factory()->create([
            'trust_relationship_id' => $relationship->id,
            'status' => 'rejected'
        ]);

        $rejected = TrustBalanceAdjustmentRequest::rejected()->get();
        $this->assertCount(1, $rejected);
        $this->assertEquals('rejected', $rejected->first()->status);
    }
}
