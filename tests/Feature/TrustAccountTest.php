<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrustAccountTest extends TestCase
{
    use RefreshDatabase;

    // ── credit() ────────────────────────────────────────────────────

    public function test_credit_creates_pending_adjustment_request(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $manager = User::factory()->create();
        $trustedLocation->addUser($manager, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 250.00, 'description' => 'Test credit adjustment']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $relationship->id,
            'amount' => 250.00,
            'type' => 'credit',
            'status' => 'pending',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $location->id,
        ]);
    }

    public function test_credit_notifies_counterparty_managers(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $manager = User::factory()->create();
        $trustedLocation->addUser($manager, 'inventory_manager');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Credit notification test']
        );

        Notification::assertSentTo($manager, TrustBalanceAdjustmentRequestNotification::class);
    }

    public function test_credit_validates_required_fields(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            []
        );

        $response->assertSessionHasErrors(['amount', 'description']);
    }

    public function test_credit_validates_minimum_amount(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 0, 'description' => 'Too small']
        );

        $response->assertSessionHasErrors(['amount']);
    }

    public function test_credit_requires_authorization(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'member');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Unauthorized credit']
        );

        $response->assertForbidden();
    }

    public function test_credit_fails_for_nonexistent_trust_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'No relationship']
        );

        $response->assertNotFound();
    }

    public function test_credit_fails_for_revoked_trust_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Use reverse direction so status/revoked_at filters apply
        TrustRelationship::factory()->create([
            'requester_location_id' => $trustedLocation->id,
            'requested_location_id' => $location->id,
            'status' => 'approved',
            'revoked_at' => now(),
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Revoked relationship']
        );

        $response->assertNotFound();
    }

    // ── debit() ─────────────────────────────────────────────────────

    public function test_debit_creates_pending_adjustment_request(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $manager = User::factory()->create();
        $trustedLocation->addUser($manager, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 500.00,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location, $trustedLocation]),
            ['amount' => 75.50, 'description' => 'Test debit adjustment']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $relationship->id,
            'amount' => 75.50,
            'type' => 'debit',
            'status' => 'pending',
            'requested_by_user_id' => $user->id,
            'requested_by_location_id' => $location->id,
        ]);
    }

    public function test_debit_notifies_counterparty_managers(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $manager = User::factory()->create();
        $trustedLocation->addUser($manager, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'balance' => 100.00,
        ]);

        $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location, $trustedLocation]),
            ['amount' => 50.00, 'description' => 'Debit notification test']
        );

        Notification::assertSentTo($manager, TrustBalanceAdjustmentRequestNotification::class);
    }

    public function test_debit_validates_required_fields(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location, $trustedLocation]),
            []
        );

        $response->assertSessionHasErrors(['amount', 'description']);
    }

    public function test_debit_requires_authorization(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'member');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Unauthorized debit']
        );

        $response->assertForbidden();
    }

    public function test_debit_fails_for_nonexistent_trust_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.debit', [$location, $trustedLocation]),
            ['amount' => 50.00, 'description' => 'No relationship']
        );

        $response->assertNotFound();
    }

    // ── update() ────────────────────────────────────────────────────

    public function test_update_trust_relationship_settings(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'emergency_override' => false,
            'notes' => null,
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            [
                'emergency_override' => true,
                'notes' => 'Updated notes',
            ]
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $relationship->refresh();
        $this->assertTrue($relationship->emergency_override);
        $this->assertEquals('Updated notes', $relationship->notes);
    }

    public function test_update_applies_charge_setting_for_requester_side(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'requester_charge_setting' => 'ask',
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['charge_setting' => 'always']
        );

        $relationship->refresh();
        $this->assertEquals('always', $relationship->requester_charge_setting);
    }

    public function test_update_applies_charge_setting_for_requested_side(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $trustedLocation->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'requested_charge_setting' => 'ask',
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$trustedLocation, $location]),
            ['charge_setting' => 'never']
        );

        $relationship->refresh();
        $this->assertEquals('never', $relationship->requested_charge_setting);
    }

    public function test_update_applies_allow_inventory_browsing_for_requester_side(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'requester_allow_inventory_browsing' => false,
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['allow_inventory_browsing' => true]
        );

        $relationship->refresh();
        $this->assertTrue($relationship->requester_allow_inventory_browsing);
    }

    public function test_update_applies_allow_inventory_browsing_for_requested_side(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $trustedLocation->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'requested_allow_inventory_browsing' => false,
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$trustedLocation, $location]),
            ['allow_inventory_browsing' => true]
        );

        $relationship->refresh();
        $this->assertTrue($relationship->requested_allow_inventory_browsing);
    }

    public function test_update_creates_audit_log_entry(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'emergency_override' => false,
        ]);

        $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['emergency_override' => true]
        );

        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $relationship->id,
            'type' => 'audit',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $location->id,
        ]);
    }

    public function test_update_requires_authorization(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'member');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['emergency_override' => true]
        );

        $response->assertForbidden();
    }

    public function test_update_fails_for_nonexistent_trust_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['emergency_override' => true]
        );

        $response->assertNotFound();
    }

    public function test_update_validates_charge_setting_values(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        TrustRelationship::factory()->create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->patch(
            route('locations.trust-accounts.update', [$location, $trustedLocation]),
            ['charge_setting' => 'invalid_value']
        );

        $response->assertSessionHasErrors(['charge_setting']);
    }

    // ── findActiveTrustRelationship() via public methods ────────────

    public function test_credit_works_with_reverse_direction_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        $manager = User::factory()->create();
        $trustedLocation->addUser($manager, 'admin');

        // Relationship is in reverse direction (trustedLocation requested location)
        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $trustedLocation->id,
            'requested_location_id' => $location->id,
            'status' => 'approved',
            'balance' => 0,
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Reverse direction credit']
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('trust_balance_adjustment_requests', [
            'trust_relationship_id' => $relationship->id,
            'type' => 'credit',
            'status' => 'pending',
        ]);
    }

    public function test_credit_fails_for_pending_trust_relationship(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $location = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Use reverse direction so status filter applies
        TrustRelationship::factory()->create([
            'requester_location_id' => $trustedLocation->id,
            'requested_location_id' => $location->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->post(
            route('locations.trust-accounts.credit', [$location, $trustedLocation]),
            ['amount' => 100.00, 'description' => 'Pending relationship']
        );

        $response->assertNotFound();
    }
}
