<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_credit_returns_true_for_credit_type(): void
    {
        $transaction = $this->createTransaction('credit');

        $this->assertTrue($transaction->isCredit());
        $this->assertFalse($transaction->isDebit());
        $this->assertFalse($transaction->isTransferCharge());
        $this->assertFalse($transaction->isAudit());
    }

    public function test_is_debit_returns_true_for_debit_type(): void
    {
        $transaction = $this->createTransaction('debit');

        $this->assertTrue($transaction->isDebit());
        $this->assertFalse($transaction->isCredit());
        $this->assertFalse($transaction->isTransferCharge());
        $this->assertFalse($transaction->isAudit());
    }

    public function test_is_transfer_charge_returns_true_for_transfer_charge_type(): void
    {
        $transaction = $this->createTransaction('transfer_charge');

        $this->assertTrue($transaction->isTransferCharge());
        $this->assertFalse($transaction->isCredit());
        $this->assertFalse($transaction->isDebit());
        $this->assertFalse($transaction->isAudit());
    }

    public function test_is_audit_returns_true_for_audit_type(): void
    {
        $transaction = $this->createTransaction('audit');

        $this->assertTrue($transaction->isAudit());
        $this->assertFalse($transaction->isCredit());
        $this->assertFalse($transaction->isDebit());
        $this->assertFalse($transaction->isTransferCharge());
    }

    public function test_updated_at_is_null(): void
    {
        $this->assertNull(TrustRelationshipTransaction::UPDATED_AT);
    }

    public function test_trust_relationship_relationship(): void
    {
        $relationship = TrustRelationship::factory()->approved()->create();
        $user = User::factory()->create();

        $transaction = TrustRelationshipTransaction::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'credit',
            'balance_after' => 50.00,
            'description' => 'Test',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $relationship->requester_location_id,
        ]);

        $this->assertInstanceOf(TrustRelationship::class, $transaction->trustRelationship);
        $this->assertEquals($relationship->id, $transaction->trustRelationship->id);
    }

    public function test_transfer_relationship(): void
    {
        $relationship = TrustRelationship::factory()->approved()->create();
        $user = User::factory()->create();
        $transfer = Transfer::factory()->create();

        $transaction = TrustRelationshipTransaction::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'transfer_charge',
            'balance_after' => 50.00,
            'description' => 'Test',
            'transfer_id' => $transfer->id,
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $relationship->requester_location_id,
        ]);

        $this->assertInstanceOf(Transfer::class, $transaction->transfer);
        $this->assertEquals($transfer->id, $transaction->transfer->id);
    }

    public function test_performed_by_relationship(): void
    {
        $relationship = TrustRelationship::factory()->approved()->create();
        $user = User::factory()->create();

        $transaction = TrustRelationshipTransaction::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'credit',
            'balance_after' => 50.00,
            'description' => 'Test',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $relationship->requester_location_id,
        ]);

        $this->assertInstanceOf(User::class, $transaction->performedBy);
        $this->assertEquals($user->id, $transaction->performedBy->id);
    }

    public function test_performed_by_location_relationship(): void
    {
        $relationship = TrustRelationship::factory()->approved()->create();
        $user = User::factory()->create();

        $transaction = TrustRelationshipTransaction::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 50.00,
            'type' => 'credit',
            'balance_after' => 50.00,
            'description' => 'Test',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $relationship->requester_location_id,
        ]);

        $this->assertInstanceOf(Location::class, $transaction->performedByLocation);
        $this->assertEquals($relationship->requester_location_id, $transaction->performedByLocation->id);
    }

    private function createTransaction(string $type): TrustRelationshipTransaction
    {
        $relationship = TrustRelationship::factory()->approved()->create();
        $user = User::factory()->create();

        return TrustRelationshipTransaction::create([
            'trust_relationship_id' => $relationship->id,
            'amount' => 100.00,
            'type' => $type,
            'balance_after' => 100.00,
            'description' => 'Test transaction',
            'performed_by_user_id' => $user->id,
            'performed_by_location_id' => $relationship->requester_location_id,
        ]);
    }
}
