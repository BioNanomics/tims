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
use Tests\TestCase;

/**
 * Test that trust balance adjustment notification URLs are correct
 * and point to existing routes after the trust relationship detail page refactor.
 */
class TrustBalanceAdjustmentNotificationUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_notification_url_points_to_trust_relationship_detail_page(): void
    {
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA->users()->attach($userA->id, ['role' => 'admin']);
        $locationB->users()->attach($userB->id, ['role' => 'admin']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $userA->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit request',
            'status' => 'pending',
        ]);

        $notification = new TrustBalanceAdjustmentRequestNotification($request);
        $data = $notification->toArray($userB);

        // Verify URL is present
        $this->assertArrayHasKey('url', $data);

        // Verify URL points to trust relationship detail page
        $expectedUrl = route('locations.trust-relationships.show', [
            'location' => $locationB->id,
            'trustRelationship' => $trustRelationship->id,
        ]);
        $this->assertEquals($expectedUrl, $data['url']);

        // Verify the URL is accessible
        $response = $this->actingAs($userB)->get($data['url']);
        $response->assertOk();
    }

    public function test_approved_notification_url_points_to_trust_relationship_detail_page(): void
    {
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $userA = User::factory()->create();
        $locationA->users()->attach($userA->id, ['role' => 'admin']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $userA->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit request',
            'status' => 'approved',
        ]);

        $notification = new TrustBalanceAdjustmentApprovedNotification($request);
        $data = $notification->toArray($userA);

        // Verify URL is present
        $this->assertArrayHasKey('url', $data);

        // Verify URL points to trust relationship detail page
        $expectedUrl = route('locations.trust-relationships.show', [
            'location' => $locationA->id,
            'trustRelationship' => $trustRelationship->id,
        ]);
        $this->assertEquals($expectedUrl, $data['url']);

        // Verify the URL is accessible
        $response = $this->actingAs($userA)->get($data['url']);
        $response->assertOk();
    }

    public function test_rejected_notification_url_points_to_trust_relationship_detail_page(): void
    {
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $userA = User::factory()->create();
        $locationA->users()->attach($userA->id, ['role' => 'admin']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $userA->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit request',
            'status' => 'rejected',
        ]);

        $notification = new TrustBalanceAdjustmentRejectedNotification($request);
        $data = $notification->toArray($userA);

        // Verify URL is present
        $this->assertArrayHasKey('url', $data);

        // Verify URL points to trust relationship detail page
        $expectedUrl = route('locations.trust-relationships.show', [
            'location' => $locationA->id,
            'trustRelationship' => $trustRelationship->id,
        ]);
        $this->assertEquals($expectedUrl, $data['url']);

        // Verify the URL is accessible
        $response = $this->actingAs($userA)->get($data['url']);
        $response->assertOk();
    }

    public function test_request_notification_email_contains_correct_url(): void
    {
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA->users()->attach($userA->id, ['role' => 'admin']);
        $locationB->users()->attach($userB->id, ['role' => 'admin']);

        $trustRelationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $trustRelationship->id,
            'requested_by_location_id' => $locationA->id,
            'requested_by_user_id' => $userA->id,
            'type' => 'credit',
            'amount' => 100.00,
            'description' => 'Test credit request',
            'status' => 'pending',
        ]);

        $notification = new TrustBalanceAdjustmentRequestNotification($request);
        $mail = $notification->toMail($userB);

        // Verify the action URL is correct
        $expectedUrl = route('locations.trust-relationships.show', [
            'location' => $locationB->id,
            'trustRelationship' => $trustRelationship->id,
        ]);

        $this->assertEquals($expectedUrl, $mail->actionUrl);
    }
}

