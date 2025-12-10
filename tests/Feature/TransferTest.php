<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustAccount;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTest extends TestCase
{
    use RefreshDatabase;

    protected function createTrustRelationship(Location $locationA, Location $locationB): void
    {
        // Create trust relationship
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
        ]);

        // Create bidirectional trust accounts
        TrustAccount::create([
            'location_id' => $locationA->id,
            'trusted_location_id' => $locationB->id,
            'balance' => 1000.00,
        ]);

        TrustAccount::create([
            'location_id' => $locationB->id,
            'trusted_location_id' => $locationA->id,
            'balance' => 1000.00,
        ]);
    }

    public function test_admin_can_create_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        // Create trust relationship
        $this->createTrustRelationship($locationA, $locationB);

        // Create item at location A
        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
            'notes' => 'Test transfer',
        ]);

        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'quantity_requested' => 5,
            'status' => 'pending',
            'transfer_type' => 'permanent',
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'transfer_requested',
        ]);
    }

    public function test_cannot_create_transfer_without_trust_relationship(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertSessionHasErrors('other_location_id');
        $this->assertDatabaseMissing('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);
    }

    public function test_source_can_approve_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // LocationB requests items FROM LocationA
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Source (locationA) approves the request
        $response = $this->actingAs($userA)->post(route('locations.transfers.approve', [$locationA, $transfer]), [
            'quantity_approved' => 5,
        ]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved',
            'quantity_approved' => 5,
            'approved_by_user_id' => $userA->id,
        ]);
    }

    public function test_source_can_partially_approve_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // LocationB requests items FROM LocationA
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 10,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
        ]);

        // Source (locationA) partially approves
        $response = $this->actingAs($userA)->post(route('locations.transfers.approve', [$locationA, $transfer]), [
            'quantity_approved' => 5,
        ]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved',
            'quantity_approved' => 5,
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'transfer_id' => $transfer->id,
            'quantity' => 5,
        ]);
    }

    public function test_source_can_reject_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // LocationB requests items FROM LocationA
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Source (locationA) rejects the request
        $response = $this->actingAs($userA)->post(route('locations.transfers.reject', [$locationA, $transfer]), [
            'notes' => 'Not needed',
        ]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'rejected',
        ]);
    }

    public function test_source_can_cancel_approved_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Source can cancel APPROVED transfers (before destination completes them)
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        $response = $this->actingAs($userA)->post(route('locations.transfers.cancel', [$locationA, $transfer]));

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_destination_can_cancel_pending_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Destination (requester) can cancel their own PENDING request
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        $response = $this->actingAs($userB)->post(route('locations.transfers.cancel', [$locationB, $transfer]));

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_can_complete_transfer_with_new_item(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'create_new_item' => true,
        ]);

        // Check source item quantity reduced
        $this->assertEquals(5, $item->fresh()->quantity_on_hand);

        // Check new item created at destination
        $this->assertDatabaseHas('items', [
            'location_id' => $locationB->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
        ]);

        // Check transfer completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed',
        ]);
    }

    public function test_can_complete_transfer_with_merge(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $sourceItem = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $existingItem = $locationB->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 3,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
        ]);

        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'create_new_item' => false,
            'merge_with_item_id' => $existingItem->id,
        ]);

        // Check source item quantity reduced
        $this->assertEquals(5, $sourceItem->fresh()->quantity_on_hand);

        // Check existing item quantity increased
        $this->assertEquals(8, $existingItem->fresh()->quantity_on_hand);

        // Check transfer item marked as merged
        $this->assertDatabaseHas('transfer_items', [
            'transfer_id' => $transfer->id,
            'destination_item_id' => $existingItem->id,
            'merged' => true,
        ]);
    }

    public function test_can_create_loan_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7)->toDateTimeString(),
        ]);

        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'loan',
            'quantity_requested' => 2,
        ]);
    }

    public function test_can_request_incoming_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        // Create trust relationship
        $this->createTrustRelationship($locationA, $locationB);

        // Create item at location B (the source)
        $item = $locationB->items()->create([
            'name' => 'Remote Item',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Request items FROM locationB TO locationA (incoming to A)
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'incoming',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
            'notes' => 'Requesting items from B',
        ]);

        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'quantity_requested' => 3,
            'status' => 'pending',
            'transfer_type' => 'permanent',
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'source_item_id' => $item->id,
            'quantity' => 3,
        ]);
    }

    public function test_can_fetch_items_from_trusted_location(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Create trust relationship
        $this->createTrustRelationship($locationA, $locationB);

        // Create items at location B
        $locationB->items()->create([
            'name' => 'Item One',
            'item_number' => 'ITEM-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $locationB->items()->create([
            'name' => 'Item Two',
            'item_number' => 'ITEM-002',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.items-from', [
            'location' => $locationA->id,
            'sourceLocation' => $locationB->id,
        ]));

        $response->assertOk();
        $response->assertJsonCount(2);
        $response->assertJsonFragment(['name' => 'Item One']);
        $response->assertJsonFragment(['name' => 'Item Two']);
    }

    public function test_cannot_fetch_items_from_untrusted_location(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // No trust relationship!

        $response = $this->actingAs($user)->get(route('locations.transfers.items-from', [
            'location' => $locationA->id,
            'sourceLocation' => $locationB->id,
        ]));

        $response->assertForbidden();
    }

    public function test_member_cannot_create_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'member');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertForbidden();
    }
}
