<?php

namespace Tests\Unit\Services;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferServiceTest extends TestCase
{
    use RefreshDatabase;

    protected TransferService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TransferService();
    }

    // ---------------------------------------------------------------
    // findActiveTrustRelationship
    // ---------------------------------------------------------------

    public function test_find_active_trust_relationship_returns_approved_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $trust = TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $result = $this->service->findActiveTrustRelationship($locationA, $locationB);

        $this->assertNotNull($result);
        $this->assertEquals($trust->id, $result->id);
    }

    public function test_find_active_trust_relationship_returns_relationship_regardless_of_order(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $trust = TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        // Pass locations in reverse order
        $result = $this->service->findActiveTrustRelationship($locationB, $locationA);

        $this->assertNotNull($result);
        $this->assertEquals($trust->id, $result->id);
    }

    public function test_find_active_trust_relationship_returns_null_when_pending(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $result = $this->service->findActiveTrustRelationship($locationA, $locationB);

        $this->assertNull($result);
    }

    public function test_find_active_trust_relationship_returns_null_when_revoked(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->revoked()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $result = $this->service->findActiveTrustRelationship($locationA, $locationB);

        $this->assertNull($result);
    }

    public function test_find_active_trust_relationship_returns_null_when_none_exists(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $result = $this->service->findActiveTrustRelationship($locationA, $locationB);

        $this->assertNull($result);
    }

    // ---------------------------------------------------------------
    // canTransferTo
    // ---------------------------------------------------------------

    public function test_can_transfer_to_blocks_self_transfer(): void
    {
        $location = Location::factory()->create();

        $result = $this->service->canTransferTo($location, $location, 'ad_hoc');

        $this->assertFalse($result['allowed']);
        $this->assertEquals('Cannot transfer items to the same location.', $result['reason']);
    }

    public function test_can_transfer_to_allows_ad_hoc_without_trust_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $result = $this->service->canTransferTo($locationA, $locationB, 'ad_hoc');

        $this->assertTrue($result['allowed']);
        $this->assertNull($result['reason']);
    }

    public function test_can_transfer_to_requires_trust_relationship_for_trusted_type(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $result = $this->service->canTransferTo($locationA, $locationB, 'trusted');

        $this->assertFalse($result['allowed']);
        $this->assertEquals('No active trust relationship exists with the destination location.', $result['reason']);
    }

    public function test_can_transfer_to_allows_trusted_with_active_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $result = $this->service->canTransferTo($locationA, $locationB, 'trusted');

        $this->assertTrue($result['allowed']);
        $this->assertNull($result['reason']);
    }

    public function test_can_transfer_to_blocks_trusted_with_revoked_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->revoked()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $result = $this->service->canTransferTo($locationA, $locationB, 'trusted');

        $this->assertFalse($result['allowed']);
    }

    public function test_can_transfer_to_allows_loan_without_trust_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $result = $this->service->canTransferTo($locationA, $locationB, 'loan');

        $this->assertTrue($result['allowed']);
        $this->assertNull($result['reason']);
    }

    // ---------------------------------------------------------------
    // Transfer::calculateTotalValue
    // ---------------------------------------------------------------

    public function test_calculate_total_value_with_single_item(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 25.50,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 4,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems.sourceItem');

        $result = $transfer->calculateTotalValue();

        $this->assertEquals(102.00, $result); // 4 * 25.50
    }

    public function test_calculate_total_value_with_multiple_items(): void
    {
        $location = Location::factory()->create();

        $itemA = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 10.00,
            'quantity_on_hand' => 100,
        ]);

        $itemB = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 5.50,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $itemA->id,
            'quantity' => 3,
            'quantity_approved' => null,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $itemB->id,
            'quantity' => 2,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems.sourceItem');

        $result = $transfer->calculateTotalValue();

        $this->assertEquals(41.00, $result); // (3 * 10.00) + (2 * 5.50)
    }

    public function test_calculate_total_value_prefers_approved_quantity(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 20.00,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 10,
            'quantity_approved' => 5,
        ]);

        $transfer->load('transferItems.sourceItem');

        $result = $transfer->calculateTotalValue();

        $this->assertEquals(100.00, $result); // 5 * 20.00 (approved qty used)
    }

    public function test_calculate_total_value_handles_null_price(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'price' => null,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems.sourceItem');

        $result = $transfer->calculateTotalValue();

        $this->assertEquals(0.0, $result);
    }

    public function test_calculate_total_value_handles_no_items(): void
    {
        $transfer = Transfer::factory()->create();
        $transfer->load('transferItems.sourceItem');

        $result = $transfer->calculateTotalValue();

        $this->assertEquals(0.0, $result);
    }

    public function test_calculate_total_value_excludes_loans(): void
    {
        $location = Location::factory()->create();
        $transfer = Transfer::factory()->create(['source_location_id' => $location->id]);

        foreach ([['permanent', 10.00, 2], ['loan', 30.00, 1]] as [$type, $price, $quantity]) {
            TransferItem::factory()->create([
                'transfer_id' => $transfer->id,
                'source_item_id' => Item::factory()->create(['location_id' => $location->id, 'price' => $price])->id,
                'quantity' => $quantity,
                'quantity_approved' => null,
                'transfer_type' => $type,
            ]);
        }

        $transfer->load('transferItems.sourceItem');

        $this->assertEquals(20.00, $transfer->calculateTotalValue());
    }

    // ---------------------------------------------------------------
    // validateTransferCompletion
    // ---------------------------------------------------------------

    public function test_validate_transfer_completion_passes_with_sufficient_inventory(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 50,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 10,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems');

        $result = $this->service->validateTransferCompletion($transfer);

        $this->assertTrue($result['valid']);
        $this->assertEmpty($result['errors']);
    }

    public function test_validate_transfer_completion_fails_with_insufficient_inventory(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 3,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 10,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems');

        $result = $this->service->validateTransferCompletion($transfer);

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('Insufficient quantity', $result['errors'][0]);
    }

    public function test_validate_transfer_completion_uses_approved_quantity(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 8,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 20,
            'quantity_approved' => 5,
        ]);

        $transfer->load('transferItems');

        $result = $this->service->validateTransferCompletion($transfer);

        $this->assertTrue($result['valid']);
        $this->assertEmpty($result['errors']);
    }

    public function test_validate_transfer_completion_handles_deleted_source_item(): void
    {
        $location = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 50,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
        ]);

        // Delete the source item to simulate it no longer existing
        $sourceItemId = $sourceItem->id;
        $sourceItem->delete();

        $transfer->load('transferItems');

        $result = $this->service->validateTransferCompletion($transfer);

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString("Source item #{$sourceItemId} no longer exists", $result['errors'][0]);
    }

    public function test_validate_transfer_completion_reports_multiple_errors(): void
    {
        $location = Location::factory()->create();

        $itemA = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 1,
        ]);

        $itemB = Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 2,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $itemA->id,
            'quantity' => 100,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $itemB->id,
            'quantity' => 100,
        ]);

        $transfer->load('transferItems');

        $result = $this->service->validateTransferCompletion($transfer);

        $this->assertFalse($result['valid']);
        $this->assertCount(2, $result['errors']);
    }

    // ---------------------------------------------------------------
    // applyTrustCharge
    // ---------------------------------------------------------------

    public function test_apply_trust_charge_with_always_setting(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $trust = TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'always',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'charge_applied' => false,
            'charge_amount' => null,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 50.00);

        $this->assertTrue($result);

        $transfer->refresh();
        $this->assertTrue($transfer->charge_applied);
        $this->assertEquals(50.00, $transfer->charge_amount);
        $this->assertNotNull($transfer->trust_relationship_transaction_id);
    }

    public function test_apply_trust_charge_with_ask_setting_when_charge_applied_is_true(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'ask',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'charge_applied' => true,
            'charge_amount' => null,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 30.00);

        $this->assertTrue($result);

        $transfer->refresh();
        $this->assertTrue($transfer->charge_applied);
    }

    public function test_apply_trust_charge_with_ask_setting_when_charge_applied_is_false(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'ask',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'charge_applied' => false,
            'charge_amount' => null,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 30.00);

        $this->assertFalse($result);

        $transfer->refresh();
        $this->assertNull($transfer->trust_relationship_transaction_id);
    }

    public function test_apply_trust_charge_with_never_setting(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'never',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'charge_applied' => true,
            'charge_amount' => null,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 50.00);

        $this->assertFalse($result);
    }

    public function test_apply_trust_charge_returns_false_when_no_trust_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 50.00);

        $this->assertFalse($result);
    }

    public function test_apply_trust_charge_returns_false_for_zero_amount(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'always',
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 0.00);

        $this->assertFalse($result);
    }

    public function test_apply_trust_charge_returns_false_for_negative_amount(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'always',
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, -10.00);

        $this->assertFalse($result);
    }

    public function test_apply_trust_charge_does_not_overwrite_existing_charge_amount(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'always',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'charge_applied' => false,
            'charge_amount' => 75.00,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems']);

        $result = $this->service->applyTrustCharge($transfer, $user, 50.00);

        $this->assertTrue($result);

        $transfer->refresh();
        // charge_amount should remain 75.00 since it was already set
        $this->assertEquals(75.00, $transfer->charge_amount);
    }

    // ---------------------------------------------------------------
    // processInventoryAdjustment
    // ---------------------------------------------------------------

    public function test_process_inventory_adjustment_decrements_source_and_increments_destination(): void
    {
        $sourceLocation = Location::factory()->create();
        $destinationLocation = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 100,
        ]);

        $destinationItem = Item::factory()->create([
            'location_id' => $destinationLocation->id,
            'quantity_on_hand' => 20,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destinationLocation->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 15,
            'quantity_approved' => null,
        ]);

        $transfer->load('transferItems.sourceItem', 'transferItems.destinationItem');

        $result = $this->service->processInventoryAdjustment($transfer, $user);

        $this->assertEquals(1, $result['source_adjusted']);
        $this->assertEquals(1, $result['destination_adjusted']);

        $sourceItem->refresh();
        $destinationItem->refresh();

        $this->assertEquals(85, $sourceItem->quantity_on_hand);
        $this->assertEquals(35, $destinationItem->quantity_on_hand);
    }

    public function test_process_inventory_adjustment_uses_approved_quantity(): void
    {
        $sourceLocation = Location::factory()->create();
        $destinationLocation = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 100,
        ]);

        $destinationItem = Item::factory()->create([
            'location_id' => $destinationLocation->id,
            'quantity_on_hand' => 20,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destinationLocation->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 50,
            'quantity_approved' => 10,
        ]);

        $transfer->load('transferItems.sourceItem', 'transferItems.destinationItem');

        $result = $this->service->processInventoryAdjustment($transfer, $user);

        $sourceItem->refresh();
        $destinationItem->refresh();

        // Should use approved quantity (10), not requested (50)
        $this->assertEquals(90, $sourceItem->quantity_on_hand);
        $this->assertEquals(30, $destinationItem->quantity_on_hand);
    }

    public function test_process_inventory_adjustment_handles_no_destination_item(): void
    {
        $sourceLocation = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 50,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => null,
            'quantity' => 5,
        ]);

        $transfer->load('transferItems.sourceItem', 'transferItems.destinationItem');

        $result = $this->service->processInventoryAdjustment($transfer, $user);

        $this->assertEquals(1, $result['source_adjusted']);
        $this->assertEquals(0, $result['destination_adjusted']);

        $sourceItem->refresh();
        $this->assertEquals(45, $sourceItem->quantity_on_hand);
    }

    public function test_process_inventory_adjustment_handles_multiple_items(): void
    {
        $sourceLocation = Location::factory()->create();
        $destinationLocation = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItemA = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 100,
        ]);

        $sourceItemB = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 200,
        ]);

        $destItemA = Item::factory()->create([
            'location_id' => $destinationLocation->id,
            'quantity_on_hand' => 10,
        ]);

        $destItemB = Item::factory()->create([
            'location_id' => $destinationLocation->id,
            'quantity_on_hand' => 20,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destinationLocation->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItemA->id,
            'destination_item_id' => $destItemA->id,
            'quantity' => 25,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItemB->id,
            'destination_item_id' => $destItemB->id,
            'quantity' => 30,
        ]);

        $transfer->load('transferItems.sourceItem', 'transferItems.destinationItem');

        $result = $this->service->processInventoryAdjustment($transfer, $user);

        $this->assertEquals(2, $result['source_adjusted']);
        $this->assertEquals(2, $result['destination_adjusted']);

        $sourceItemA->refresh();
        $sourceItemB->refresh();
        $destItemA->refresh();
        $destItemB->refresh();

        $this->assertEquals(75, $sourceItemA->quantity_on_hand);
        $this->assertEquals(170, $sourceItemB->quantity_on_hand);
        $this->assertEquals(35, $destItemA->quantity_on_hand);
        $this->assertEquals(50, $destItemB->quantity_on_hand);
    }

    // ---------------------------------------------------------------
    // logTransferHistory
    // ---------------------------------------------------------------

    public function test_log_transfer_history_creates_history_entry(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        $transferItem = TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
        ]);

        $transferItem->load('sourceItem');

        $this->service->logTransferHistory(
            $transferItem,
            'transfer_out',
            $user,
            'Transfer completed',
            ['custom_key' => 'custom_value']
        );

        $this->assertDatabaseHas('item_history', [
            'item_id' => $sourceItem->id,
            'location_id' => $location->id,
            'event_type' => 'transfer_out',
            'user_id' => $user->id,
            'notes' => 'Transfer completed',
        ]);

        $history = ItemHistory::where('item_id', $sourceItem->id)->first();
        $metadata = $history->metadata;

        $this->assertEquals($transfer->id, $metadata['transfer_id']);
        $this->assertEquals($transferItem->id, $metadata['transfer_item_id']);
        $this->assertEquals('custom_value', $metadata['custom_key']);
    }

    public function test_log_transfer_history_handles_missing_source_item(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $location->id,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
        ]);

        $transferItem = TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
        ]);

        // Delete the source item
        $sourceItem->delete();

        // Reload without the source item
        $transferItem->load('sourceItem');

        // Should not throw, just log a warning
        $this->service->logTransferHistory(
            $transferItem,
            'transfer_out',
            $user,
            'Transfer completed'
        );

        $this->assertDatabaseMissing('item_history', [
            'item_id' => $sourceItem->id,
        ]);
    }

    // ---------------------------------------------------------------
    // finalizeFullApproval
    // ---------------------------------------------------------------

    public function test_finalize_full_approval_sets_status_and_quantities(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
            'requested_by_user_id' => $user->id,
        ]);

        $transferItem = TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
        ]);

        $this->service->finalizeFullApproval($transfer, $user);

        $transfer->refresh();
        $transferItem->refresh();

        $this->assertEquals('approved', $transfer->status);
        $this->assertEquals(5, $transfer->quantity_approved);
        $this->assertEquals($user->id, $transfer->approved_by_user_id);
        $this->assertEquals(5, $transferItem->quantity_approved);
    }

    public function test_finalize_full_approval_skips_charge_when_flag_is_false(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
        ]);

        // Should not throw even with no trust relationship when applyCharge is false
        $this->service->finalizeFullApproval($transfer, $user, false);

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNull($transfer->trust_relationship_transaction_id);
    }

    // ---------------------------------------------------------------
    // sendApprovalNotification
    // ---------------------------------------------------------------

    public function test_send_approval_notification_does_not_throw_with_no_location(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => null,
            'destination_location_id' => null,
        ]);

        // Should not throw
        $this->service->sendApprovalNotification($transfer, 'sender');
        $this->service->sendApprovalNotification($transfer, 'receiver');

        $this->assertTrue(true); // No exception thrown
    }

    // ---------------------------------------------------------------
    // charged_unit_price
    // ---------------------------------------------------------------

    /**
     * @return array{0: User, 1: Transfer, 2: TransferItem, 3: TransferItem, 4: TransferItem}
     */
    private function createChargeableTransfer(string $status = 'approved'): array
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requester_charge_setting' => 'always',
            'balance' => 0,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => $status,
            'charge_applied' => false,
            'charge_amount' => null,
        ]);

        $line = fn (float $price, int $quantity, string $type = 'permanent') => TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => Item::factory()->create(['location_id' => $locationA->id, 'price' => $price])->id,
            'quantity' => $quantity,
            'quantity_approved' => $quantity,
            'transfer_type' => $type,
        ]);

        $drill = $line(40.00, 1);
        $bolts = $line(2.50, 4);
        $loan = $line(99.00, 1, 'loan');

        $transfer->load(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem']);

        return [$user, $transfer, $drill, $bolts, $loan];
    }

    public function test_apply_trust_charge_records_unit_price_of_each_charged_line(): void
    {
        [$user, $transfer, $drill, $bolts, $loan] = $this->createChargeableTransfer();

        $this->assertTrue($this->service->applyTrustCharge($transfer, $user, 50.00));

        $this->assertSame('40.0000', $drill->fresh()->charged_unit_price);
        $this->assertSame('2.5000', $bolts->fresh()->charged_unit_price);
        $this->assertNull($loan->fresh()->charged_unit_price);
    }

    public function test_apply_trust_charge_on_approval_records_unit_prices(): void
    {
        [$user, $transfer, $drill, $bolts] = $this->createChargeableTransfer();

        $this->service->applyTrustChargeOnApproval($transfer, $user);

        $this->assertNotNull($transfer->fresh()->trust_relationship_transaction_id);
        $this->assertSame('40.0000', $drill->fresh()->charged_unit_price);
        $this->assertSame('2.5000', $bolts->fresh()->charged_unit_price);
    }

    public function test_apply_completion_trust_charge_records_unit_prices(): void
    {
        [$user, $transfer, $drill, $bolts, $loan] = $this->createChargeableTransfer('completed');

        $this->service->applyCompletionTrustCharge($transfer, $user, 50.00, 2);

        $this->assertNotNull($transfer->fresh()->trust_relationship_transaction_id);
        $this->assertSame('40.0000', $drill->fresh()->charged_unit_price);
        $this->assertSame('2.5000', $bolts->fresh()->charged_unit_price);
        $this->assertNull($loan->fresh()->charged_unit_price);
    }

    public function test_auto_complete_does_not_charge_for_a_priced_loan_next_to_a_free_item(): void
    {
        [$user, $transfer, $drill, $bolts, $loan] = $this->createChargeableTransfer();
        Item::whereKey([$drill->source_item_id, $bolts->source_item_id])->update(['price' => 0]);
        TransferItem::where('transfer_id', $transfer->id)->update(['completion_option' => 'create_new']);
        $transfer = Transfer::with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])->find($transfer->id);

        $this->service->autoCompleteWithConfiguration($transfer, $user);

        $transfer->refresh();
        $this->assertSame('completed', $transfer->status);
        $this->assertNull($transfer->trust_relationship_transaction_id);
        $this->assertNull($transfer->charge_amount);
    }

    public function test_auto_complete_charges_only_permanent_lines_and_records_their_prices(): void
    {
        [$user, $transfer, $drill, $bolts, $loan] = $this->createChargeableTransfer();
        TransferItem::where('transfer_id', $transfer->id)->update(['completion_option' => 'create_new']);
        $transfer = Transfer::with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])->find($transfer->id);

        $this->service->autoCompleteWithConfiguration($transfer, $user);

        $transfer->refresh();
        $this->assertNotNull($transfer->trust_relationship_transaction_id);
        $this->assertEquals(50.00, $transfer->charge_amount); // 40 + 4 × 2.50; the $99 loan is not charged
        $this->assertSame('40.0000', $drill->fresh()->charged_unit_price);
        $this->assertSame('2.5000', $bolts->fresh()->charged_unit_price);
        $this->assertNull($loan->fresh()->charged_unit_price);
        $this->assertEqualsWithDelta(50.00, $transfer->load('transferItems.sourceItem')->calculateTotalValue(), 0.001);
    }

    public function test_apply_trust_charge_keeps_unit_prices_recorded_when_the_amount_was_calculated(): void
    {
        [$user, $transfer, $drill, $bolts] = $this->createChargeableTransfer();
        $transfer->recordChargeUnitPrices();

        Item::whereKey($drill->source_item_id)->update(['price' => 100.00]);
        $transfer->load('transferItems.sourceItem');

        $this->assertTrue($this->service->applyTrustCharge($transfer, $user, 50.00));

        $this->assertSame('40.0000', $drill->fresh()->charged_unit_price);
        $this->assertSame('2.5000', $bolts->fresh()->charged_unit_price);
    }

    public function test_skipped_charge_does_not_fill_missing_unit_prices(): void
    {
        // A transfer created before prices were saved: applyTrustCharge only fills prices when
        // it actually charges.
        [$user, $transfer, $drill] = $this->createChargeableTransfer();
        TrustRelationship::query()->update(['requester_charge_setting' => 'never']);

        $this->assertFalse($this->service->applyTrustCharge($transfer, $user, 50.00));

        $this->assertNull($drill->fresh()->charged_unit_price);
    }

    public function test_failed_charge_rolls_back_and_leaves_no_charge_state_on_the_transfer(): void
    {
        [$user, $transfer, $drill] = $this->createChargeableTransfer();

        $fail = true;
        Transfer::updating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('simulated failure after the credit');
            }
        });

        $this->assertFalse($this->service->applyTrustCharge($transfer, $user, 50.00));
        $fail = false;

        $this->assertNull($transfer->trust_relationship_transaction_id);
        $this->assertFalse((bool) $transfer->charge_applied);
        $this->assertSame(0, \App\Models\TrustRelationshipTransaction::count());
        $this->assertEquals(0, TrustRelationship::first()->balance);
        $this->assertNull($drill->fresh()->charged_unit_price);
    }

    public function test_apply_trust_charge_rethrows_concurrency_errors(): void
    {
        [$user, $transfer] = $this->createChargeableTransfer();

        $fail = true;
        Transfer::updating(function () use (&$fail) {
            if ($fail) {
                throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            $this->service->applyTrustCharge($transfer, $user, 50.00);
            $this->fail('Expected the deadlock to propagate.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        } finally {
            $fail = false;
        }
    }

    public function test_apply_trust_charge_can_skip_recording_unit_prices(): void
    {
        // FixMissingTrustCharges: today's prices aren't the ones an old charge was based on.
        [$user, $transfer, $drill] = $this->createChargeableTransfer();

        $this->assertTrue($this->service->applyTrustCharge($transfer, $user, 50.00, recordUnitPrices: false));

        $this->assertNotNull($transfer->fresh()->trust_relationship_transaction_id);
        $this->assertNull($drill->fresh()->charged_unit_price);
    }

    public function test_record_charge_unit_prices_updates_loaded_lines_in_place(): void
    {
        [, $transfer, $drill] = $this->createChargeableTransfer();
        $loaded = $transfer->transferItems->firstWhere('id', $drill->id);

        $transfer->recordChargeUnitPrices();

        $this->assertSame($loaded, $transfer->transferItems->firstWhere('id', $drill->id));
        $this->assertSame('40.0000', $loaded->charged_unit_price);
        $this->assertFalse($loaded->isDirty());
    }

    public function test_price_change_after_charge_does_not_change_value_or_split(): void
    {
        [$user, $transfer, $drill, $bolts, $loan] = $this->createChargeableTransfer();

        // Before any charge exists, the value follows current prices.
        $this->assertEqualsWithDelta(50.00, $transfer->calculateTotalValue(), 0.001);

        $this->service->applyTrustCharge($transfer, $user, 50.00);

        Item::whereKey($drill->source_item_id)->update(['price' => 100.00]);
        $transfer = Transfer::with('transferItems.sourceItem')->find($transfer->id);

        $this->assertEqualsWithDelta(50.00, $transfer->calculateTotalValue(), 0.001);
        $this->assertEquals(
            [$drill->id => 40.0, $bolts->id => 10.0, $loan->id => 0.0],
            $transfer->allocateCharge(50.00)
        );
    }

    public function test_uncharged_transfer_value_follows_current_prices(): void
    {
        [, $transfer, $drill] = $this->createChargeableTransfer('pending');

        Item::whereKey($drill->source_item_id)->update(['price' => 100.00]);
        $transfer = Transfer::with('transferItems.sourceItem')->find($transfer->id);

        $this->assertEqualsWithDelta(110.00, $transfer->calculateTotalValue(), 0.001);
    }

    // ---------------------------------------------------------------
    // applyTrustChargeOnApproval
    // ---------------------------------------------------------------

    public function test_apply_trust_charge_on_approval_skips_non_approved(): void
    {
        $user = User::factory()->create();

        $transfer = Transfer::factory()->create([
            'status' => 'pending',
        ]);

        // Should not throw or modify anything
        $this->service->applyTrustChargeOnApproval($transfer, $user);
        $transfer->refresh();
        $this->assertNull($transfer->trust_relationship_transaction_id);
    }

    public function test_apply_trust_charge_on_approval_skips_when_already_applied(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $trust = TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        // Create a real trust relationship transaction via credit
        $sourceItem = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 10,
            'price' => 10.00,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_by_user_id' => $user->id,
            'charge_amount' => 10.00,
            'charge_applied' => true,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 1,
        ]);

        // Apply the charge first time
        $this->service->applyTrustCharge($transfer, $user, 10.00);
        $transfer->refresh();
        $originalTransactionId = $transfer->trust_relationship_transaction_id;
        $this->assertNotNull($originalTransactionId);

        // Second call should not create a new transaction (skips early)
        $this->service->applyTrustChargeOnApproval($transfer, $user);
        $transfer->refresh();
        $this->assertEquals($originalTransactionId, $transfer->trust_relationship_transaction_id);
    }

    // ---------------------------------------------------------------
    // adjustInventoryOnApproval
    // ---------------------------------------------------------------

    public function test_adjust_inventory_on_approval_reduces_source_for_permanent(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 10,
            'quantity_approved' => 10,
            'transfer_type' => 'permanent',
        ]);

        $this->service->adjustInventoryOnApproval($transfer, $user);

        $sourceItem->refresh();
        $this->assertEquals(90, $sourceItem->quantity_on_hand);
    }

    public function test_adjust_inventory_on_approval_skips_loans(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $sourceItem = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 10,
            'quantity_approved' => 10,
            'transfer_type' => 'loan',
        ]);

        $this->service->adjustInventoryOnApproval($transfer, $user);

        $sourceItem->refresh();
        $this->assertEquals(100, $sourceItem->quantity_on_hand); // Unchanged for loans
    }

    public function test_adjust_inventory_on_approval_skips_non_approved(): void
    {
        $user = User::factory()->create();

        $transfer = Transfer::factory()->create([
            'status' => 'pending',
        ]);

        // Should not throw or modify anything
        $this->service->adjustInventoryOnApproval($transfer, $user);
        $this->assertTrue(true);
    }
}
