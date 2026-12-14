<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_balance_for_requester_location(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'balance' => 100.00,
            'status' => 'approved',
        ]);

        $balance = $relationship->getBalanceForLocation($relationship->requester_location_id);
        
        $this->assertEquals(100.00, $balance);
    }

    public function test_get_balance_for_requested_location(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'balance' => 100.00,
            'status' => 'approved',
        ]);

        $balance = $relationship->getBalanceForLocation($relationship->requested_location_id);
        
        // Requested location sees the negative of the balance
        $this->assertEquals(-100.00, $balance);
    }

    public function test_get_balance_throws_exception_for_invalid_location(): void
    {
        $relationship = TrustRelationship::factory()->create();
        $otherLocation = Location::factory()->create();

        $this->expectException(\InvalidArgumentException::class);
        $relationship->getBalanceForLocation($otherLocation->id);
    }

    public function test_credit_from_requester_increases_balance(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'balance' => 0,
            'status' => 'approved',
        ]);

        $transaction = $relationship->credit(
            50.00,
            $user,
            $relationship->requesterLocation,
            'Test credit from requester'
        );

        $relationship->refresh();
        $this->assertEquals(50.00, $relationship->balance);
        $this->assertEquals(50.00, $transaction->balance_after);
        $this->assertEquals('credit', $transaction->type);
    }

    public function test_credit_from_requested_decreases_balance(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'balance' => 0,
            'status' => 'approved',
        ]);

        $transaction = $relationship->credit(
            50.00,
            $user,
            $relationship->requestedLocation,
            'Test credit from requested'
        );

        $relationship->refresh();
        $this->assertEquals(-50.00, $relationship->balance);
        $this->assertEquals(-50.00, $transaction->balance_after);
    }

    public function test_debit_from_requester_decreases_balance(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'balance' => 100.00,
            'status' => 'approved',
        ]);

        $transaction = $relationship->debit(
            25.00,
            $user,
            $relationship->requesterLocation,
            'Test debit from requester'
        );

        $relationship->refresh();
        $this->assertEquals(75.00, $relationship->balance);
        $this->assertEquals(75.00, $transaction->balance_after);
        $this->assertEquals('debit', $transaction->type);
    }

    public function test_debit_from_requested_increases_balance(): void
    {
        $user = User::factory()->create();
        $relationship = TrustRelationship::factory()->create([
            'balance' => -100.00,
            'status' => 'approved',
        ]);

        $transaction = $relationship->debit(
            25.00,
            $user,
            $relationship->requestedLocation,
            'Test debit from requested'
        );

        $relationship->refresh();
        $this->assertEquals(-75.00, $relationship->balance);
        $this->assertEquals(-75.00, $transaction->balance_after);
    }

    public function test_debit_respects_negative_balance_prevention_for_requester(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['allow_negative_trust_balance' => false]);
        $requestedLocation = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'balance' => 10.00,
            'status' => 'approved',
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('negative balance');

        $relationship->debit(
            20.00,
            $user,
            $requesterLocation,
            'Test debit that would go negative'
        );
    }

    public function test_debit_checks_the_current_balance_not_a_stale_copy_for_requester(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['allow_negative_trust_balance' => false]);
        $requestedLocation = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'balance' => 100.00,
            'status' => 'approved',
        ]);

        // Another request spends most of the balance after this copy was loaded.
        TrustRelationship::whereKey($relationship->id)->update(['balance' => 10.00]);

        $refused = null;
        try {
            $relationship->debit(50.00, $user, $requesterLocation, 'Debit from a stale copy');
        } catch (\Exception $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'Expected the debit to be refused for going negative.');
        $this->assertStringContainsString('negative balance', $refused->getMessage());

        $this->assertEquals(10.00, $relationship->fresh()->balance);
        $this->assertSame(0, $relationship->transactions()->count());
    }

    public function test_debit_checks_the_current_balance_not_a_stale_copy_for_requested(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create();
        $requestedLocation = Location::factory()->create(['allow_negative_trust_balance' => false]);

        // Negative from the requester's side is positive for the requested location.
        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'balance' => -100.00,
            'status' => 'approved',
        ]);

        TrustRelationship::whereKey($relationship->id)->update(['balance' => -10.00]);

        $refused = null;
        try {
            $relationship->debit(50.00, $user, $requestedLocation, 'Debit from a stale copy');
        } catch (\Exception $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'Expected the debit to be refused for going negative.');
        $this->assertStringContainsString('negative balance', $refused->getMessage());

        $this->assertEquals(-10.00, $relationship->fresh()->balance);
        $this->assertSame(0, $relationship->transactions()->count());
    }

    public function test_debit_allows_negative_balance_when_enabled(): void
    {
        $user = User::factory()->create();
        $requesterLocation = Location::factory()->create(['allow_negative_trust_balance' => true]);
        $requestedLocation = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $requestedLocation->id,
            'balance' => 10.00,
            'status' => 'approved',
        ]);

        $transaction = $relationship->debit(
            20.00,
            $user,
            $requesterLocation,
            'Test debit that goes negative'
        );

        $relationship->refresh();
        $this->assertEquals(-10.00, $relationship->balance);
    }

    public function test_get_charge_setting_for_requester(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'requester_charge_setting' => 'always',
            'requested_charge_setting' => 'never',
        ]);

        $setting = $relationship->getChargeSettingForSender($relationship->requester_location_id);
        $this->assertEquals('always', $setting);
    }

    public function test_get_charge_setting_for_requested(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'requester_charge_setting' => 'always',
            'requested_charge_setting' => 'never',
        ]);

        $setting = $relationship->getChargeSettingForSender($relationship->requested_location_id);
        $this->assertEquals('never', $setting);
    }

    public function test_is_active_returns_true_for_approved_non_revoked(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'revoked_at' => null,
        ]);

        $this->assertTrue($relationship->isActive());
    }

    public function test_is_active_returns_false_for_pending(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'status' => 'pending',
            'revoked_at' => null,
        ]);

        $this->assertFalse($relationship->isActive());
    }

    public function test_is_active_returns_false_for_revoked(): void
    {
        $relationship = TrustRelationship::factory()->create([
            'status' => 'approved',
            'revoked_at' => now(),
        ]);

        $this->assertFalse($relationship->isActive());
    }

    public function test_credit_with_transfer_creates_transfer_charge_transaction(): void
    {
        $user = User::factory()->create();
        $transfer = \App\Models\Transfer::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'balance' => 0,
            'status' => 'approved',
        ]);

        $transaction = $relationship->credit(
            100.00,
            $user,
            $relationship->requesterLocation,
            'Transfer charge',
            $transfer
        );

        $this->assertEquals('transfer_charge', $transaction->type);
        $this->assertEquals($transfer->id, $transaction->transfer_id);
    }
}

