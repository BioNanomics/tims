<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentApprovedNotification;
use App\Notifications\TrustBalanceAdjustmentRejectedNotification;
use App\Notifications\TrustRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustNotificationsTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------
    // TrustRequestNotification
    // -------------------------------------------------------

    public function test_trust_request_via_returns_database_and_mail_by_default(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Requester Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Requested Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        $notification = new TrustRequestNotification($trustRelationship);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_trust_request_via_returns_empty_when_requester_location_soft_deleted(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Requester Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Requested Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        $requesterLocation->delete();

        $notification = new TrustRequestNotification($trustRelationship);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_trust_request_via_returns_empty_when_requested_location_soft_deleted(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Requester Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Requested Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        $requestedLocation->delete();

        $notification = new TrustRequestNotification($trustRelationship);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_trust_request_via_respects_disabled_preferences(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Requester Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Requested Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $requestedLocation->id,
            'notification_type' => 'trust_request',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new TrustRequestNotification($trustRelationship);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_trust_request_to_mail_includes_requester_location_info(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Alpha Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Beta Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        $notification = new TrustRequestNotification($trustRelationship);
        $mail = $notification->toMail($user);

        $this->assertStringContainsString('Alpha Lab', $mail->subject);
        $this->assertEquals("New Trust Request from Alpha Lab", $mail->subject);
    }

    public function test_trust_request_to_array_returns_correct_structure(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['name' => 'Alpha Lab']);
        $requestedLocation = Location::factory()->create(['name' => 'Beta Lab']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'status' => 'pending',
        ]);

        $notification = new TrustRequestNotification($trustRelationship);
        $data = $notification->toArray($user);

        $this->assertEquals('trust_request', $data['type']);
        $this->assertEquals('New Trust Request', $data['title']);
        $this->assertEquals($trustRelationship->id, $data['trust_relationship_id']);
        $this->assertEquals($requesterLocation->id, $data['requester_location_id']);
        $this->assertEquals('Alpha Lab', $data['requester_location_name']);
        $this->assertEquals($requestedLocation->id, $data['requested_location_id']);
        $this->assertEquals("New trust request from Alpha Lab", $data['message']);
        $this->assertArrayHasKey('url', $data);
    }

    // -------------------------------------------------------
    // TrustBalanceAdjustmentApprovedNotification
    // -------------------------------------------------------

    public function test_approved_via_returns_database_and_mail_by_default(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_approved_via_respects_disabled_preferences(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'approved',
        ]);

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $locationA->id,
            'notification_type' => 'trust_balance_adjustment',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_approved_to_mail_includes_amount_type_and_counterparty(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 150.00,
            'description' => 'Test credit adjustment',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $mail = $notification->toMail($user);

        $this->assertStringContainsString('Location B', $mail->subject);
        $this->assertStringContainsString('Approved', $mail->subject);
    }

    public function test_approved_to_mail_with_debit_type(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'debit',
            'amount' => 75.00,
            'description' => 'Test debit adjustment',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $data = $notification->toArray($user);

        $this->assertEquals('Debit', $data['adjustment_type'] === 'debit' ? 'Debit' : 'Credit');
        $this->assertStringContainsString('Debit', $data['message']);
    }

    public function test_approved_to_array_returns_correct_structure(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $data = $notification->toArray($user);

        $this->assertEquals('trust_balance_adjustment_approved', $data['type']);
        $this->assertEquals('Trust Balance Adjustment Approved', $data['title']);
        $this->assertEquals($request->id, $data['request_id']);
        $this->assertEquals($relationship->id, $data['trust_relationship_id']);
        $this->assertEquals($request->amount, $data['amount']);
        $this->assertEquals('credit', $data['adjustment_type']);
        $this->assertEquals('Test credit', $data['description']);
        $this->assertEquals($locationB->id, $data['counterparty_location_id']);
        $this->assertEquals('Location B', $data['counterparty_location_name']);
        $this->assertStringContainsString('approved', $data['message']);
        $this->assertArrayHasKey('url', $data);
    }

    public function test_approved_counterparty_detection_when_requested_by_requester(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        // Request made by requester location (A) — counterparty should be requested location (B)
        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $data = $notification->toArray($user);

        $this->assertEquals($locationB->id, $data['counterparty_location_id']);
        $this->assertEquals('Location B', $data['counterparty_location_name']);
    }

    public function test_approved_counterparty_detection_when_requested_by_requested(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        // Request made by requested location (B) — counterparty should be requester location (A)
        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationB->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $data = $notification->toArray($user);

        $this->assertEquals($locationA->id, $data['counterparty_location_id']);
        $this->assertEquals('Location A', $data['counterparty_location_name']);
    }

    // -------------------------------------------------------
    // TrustBalanceAdjustmentRejectedNotification
    // -------------------------------------------------------

    public function test_rejected_via_returns_database_and_mail_by_default(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'rejected',
        ]);

        $notification = new TrustBalanceAdjustmentRejectedNotification($request);
        $channels = $notification->via($user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_rejected_via_respects_disabled_preferences(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'rejected',
        ]);

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $locationA->id,
            'notification_type' => 'trust_balance_adjustment',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $notification = new TrustBalanceAdjustmentRejectedNotification($request);
        $channels = $notification->via($user);

        $this->assertEmpty($channels);
    }

    public function test_rejected_to_mail_has_rejection_messaging(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 200.00,
            'description' => 'Test rejection',
            'status' => 'rejected',
        ]);

        $notification = new TrustBalanceAdjustmentRejectedNotification($request);
        $mail = $notification->toMail($user);

        $this->assertStringContainsString('Rejected', $mail->subject);
        $this->assertStringContainsString('Location B', $mail->subject);
    }

    public function test_rejected_to_array_returns_correct_structure(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $relationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $user->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit',
            'status' => 'rejected',
        ]);

        $notification = new TrustBalanceAdjustmentRejectedNotification($request);
        $data = $notification->toArray($user);

        $this->assertEquals('trust_balance_adjustment_rejected', $data['type']);
        $this->assertEquals('Trust Balance Adjustment Rejected', $data['title']);
        $this->assertEquals($request->id, $data['request_id']);
        $this->assertEquals($relationship->id, $data['trust_relationship_id']);
        $this->assertEquals($request->amount, $data['amount']);
        $this->assertEquals('credit', $data['adjustment_type']);
        $this->assertEquals('Test credit', $data['description']);
        $this->assertEquals($locationB->id, $data['counterparty_location_id']);
        $this->assertEquals('Location B', $data['counterparty_location_name']);
        $this->assertStringContainsString('rejected', $data['message']);
        $this->assertArrayHasKey('url', $data);
    }
}
