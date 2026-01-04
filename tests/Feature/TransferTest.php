<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTest extends TestCase
{
    use RefreshDatabase;

    protected function createTrustRelationship(Location $locationA, Location $locationB): void
    {
        // Create trust relationship with initial balance
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00, // Start with zero balance
        ]);
    }

    public function test_admin_can_create_transfer(): void
    {
        $user = User::factory()->create();
        // Disable require_transfer_approval so transfers auto-approve
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => false]);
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

        // Trusted transfers with no approval requirement are auto-approved
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'quantity_requested' => 5,
            'status' => 'approved',
            'is_trusted_transfer' => true,
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'transfer_requested',
        ]);
    }

    public function test_can_create_adhoc_transfer_without_trust_relationship(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Ad-hoc transfers use pairing code flow - no destination specified
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'use_pairing_code' => true,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Ad-hoc transfers are created with pending status, join token, and null destination
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => null, // Destination unknown until receiver joins
            'quantity_requested' => 5,
            'status' => 'pending',
            'is_trusted_transfer' => false,
        ]);

        // Verify join token was generated
        $transfer = \App\Models\Transfer::where('source_location_id', $locationA->id)
            ->whereNull('destination_location_id')
            ->first();
        $this->assertNotNull($transfer);
        $this->assertNotNull($transfer->join_token);
        $this->assertEquals(64, strlen($transfer->join_token)); // 64-character hex string
        $this->assertNotNull($transfer->join_token_expires_at);
        // Sender approval is pending - they must approve after receiver joins
        $this->assertNull($transfer->sender_approved_at);
        $this->assertNull($transfer->receiver_approved_at);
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
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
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
            'status' => 'pending',
            'quantity_requested' => 10,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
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
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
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
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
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
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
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
            'transfer_type' => 'permanent',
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
            'transfer_type' => 'permanent',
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

        $expectedReturnDate = now()->addDays(7)->toDateTimeString();
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'loan',
            'expected_return_at' => $expectedReturnDate,
        ]);

        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'quantity_requested' => 2,
        ]);

        // Verify per-item transfer type and expected return date
        $this->assertDatabaseHas('transfer_items', [
            'source_item_id' => $item->id,
            'transfer_type' => 'loan',
            'quantity' => 2,
        ]);

        // Verify the transfer's effective_transfer_type accessor
        $transfer = Transfer::latest()->first();
        $this->assertEquals('loan', $transfer->effective_transfer_type);
        $this->assertTrue($transfer->hasLoanItems());
    }

    public function test_can_request_incoming_transfer(): void
    {
        $user = User::factory()->create();
        // Disable require_transfer_approval so transfers auto-approve
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => false]);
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

        // Trusted transfers with no approval requirement are auto-approved
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'quantity_requested' => 3,
            'status' => 'approved',
            'is_trusted_transfer' => true,
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'source_item_id' => $item->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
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

    public function test_adhoc_transfer_sender_can_approve(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // No trust relationship - ad-hoc transfer

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer (receiver initiates incoming request)
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
            'completion_option' => 'create_new', // Receipt configuration required for auto-complete
            'receipt_configured_at' => now(),
        ]);

        // Sender approves
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed', // Auto-completed after dual approval with receipt config
        ]);
        $transfer->refresh();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNotNull($transfer->completed_at);
    }

    public function test_adhoc_transfer_receiver_can_approve(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // No trust relationship - ad-hoc transfer

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer (sender initiates outgoing)
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
            'completion_option' => 'create_new', // Receipt configuration required for auto-complete
            'receipt_configured_at' => now(),
        ]);

        // Receiver approves
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed', // Auto-completed after dual approval with receipt config
        ]);
        $transfer->refresh();
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertNotNull($transfer->completed_at);
    }

    public function test_can_join_transfer_with_pairing_code(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer with join token
        $joinToken = Transfer::generateJoinToken();
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken,
            'join_token_expires_at' => now()->addDays(7),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
            'completion_option' => 'create_new', // Receipt config required for auto-complete
            'receipt_configured_at' => now(),
        ]);

        // Receiver joins with join token
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $joinToken,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed', // Auto-completed after dual approval with receipt config
        ]);
        $transfer->refresh();
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertNotNull($transfer->completed_at);
    }

    public function test_cannot_join_with_expired_pairing_code(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer with expired join token
        $expiredToken = Transfer::generateJoinToken();
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $expiredToken,
            'join_token_expires_at' => now()->subMinutes(5), // Expired
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Try to join with expired token
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $expiredToken,
        ]);

        $response->assertSessionHasErrors('pairing_code'); // Error key is still 'pairing_code' for backward compat
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'pending', // Still pending
        ]);
    }

    public function test_join_token_generation_format(): void
    {
        // Test that join tokens are 64-character hex strings
        for ($i = 0; $i < 10; $i++) {
            $token = \App\Models\Transfer::generateJoinToken();
            $this->assertEquals(64, strlen($token));
            $this->assertMatchesRegularExpression('/^[a-f0-9]+$/', $token);
        }
    }

    public function test_can_create_receiver_initiated_adhoc_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Receiver-initiated ad-hoc transfer - no source or items specified
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'incoming',
            'use_pairing_code' => true,
            'transfer_type' => 'permanent',
        ]);

        // Transfer created with null source, receiver auto-approves
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => null, // Source unknown until sender joins
            'destination_location_id' => $locationA->id,
            'quantity_requested' => 0, // Will be set when sender joins
            'status' => 'pending',
            'is_trusted_transfer' => false,
        ]);

        $transfer = \App\Models\Transfer::where('destination_location_id', $locationA->id)
            ->whereNull('source_location_id')
            ->first();
        $this->assertNotNull($transfer);
        $this->assertNotNull($transfer->join_token);
        // Receiver approval is pending - they must approve after sender joins
        $this->assertNull($transfer->receiver_approved_at);
        $this->assertNull($transfer->sender_approved_at);
    }

    public function test_sender_can_join_receiver_initiated_transfer_with_items(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create receiver-initiated transfer (locationB is receiver)
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => null,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 0,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        // Sender joins with item selection
        $response = $this->actingAs($userA)->post(route('locations.transfers.join.submit', $locationA), [
            'token' => $joinToken,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Transfer should now have source set and be approved (waiting for receipt configuration to complete)
        $transfer->refresh();
        $this->assertEquals($locationA->id, $transfer->source_location_id);
        $this->assertEquals($locationB->id, $transfer->destination_location_id);
        $this->assertEquals(5, $transfer->quantity_requested);
        $this->assertEquals('approved', $transfer->status); // Approved, not completed - needs receipt config
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNull($transfer->completed_at); // Not completed yet

        // Transfer item should be created
        $this->assertDatabaseHas('transfer_items', [
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);
    }

    public function test_receiver_can_join_sender_initiated_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated transfer (locationA is sender)
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            // Sender approval is pending - they must approve after receiver joins
            'sender_approved_at' => null,
            'sender_approved_by_user_id' => null,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
            'completion_option' => 'create_new', // Receipt config required for auto-complete
            'receipt_configured_at' => now(),
        ]);

        // Receiver joins (no item selection needed)
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $joinToken,
        ]);

        $response->assertRedirect();

        // Transfer should now have destination set and receiver approved, but still pending
        $transfer->refresh();
        $this->assertEquals($locationA->id, $transfer->source_location_id);
        $this->assertEquals($locationB->id, $transfer->destination_location_id);
        $this->assertEquals('pending', $transfer->status); // Still pending until sender approves
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertNull($transfer->sender_approved_at); // Sender hasn't approved yet

        // Now sender approves
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));
        $response->assertRedirect();

        // Transfer should now be auto-completed (with receipt config, auto-complete after dual approval)
        $transfer->refresh();
        $this->assertEquals('completed', $transfer->status);
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertNotNull($transfer->completed_at);

        // Verify destination item was created
        $this->assertDatabaseHas('items', [
            'location_id' => $locationB->id,
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
        ]);

        // Verify source item quantity was reduced
        $item->refresh();
        $this->assertEquals(5, $item->quantity_on_hand); // Was 10, transferred 5
    }

    public function test_trusted_transfer_requires_approval_when_source_requires_it(): void
    {
        $user = User::factory()->create();
        // Source requires approval, destination does not
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => false]);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Outgoing transfer from A to B (sender is initiator)
        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Transfer should be pending, awaiting receiver approval
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'is_trusted_transfer' => true,
        ]);

        // Sender (initiator) should be auto-approved
        $transfer = Transfer::latest()->first();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNull($transfer->receiver_approved_at);
    }

    public function test_trusted_transfer_requires_approval_when_destination_requires_it(): void
    {
        $user = User::factory()->create();
        // Source does not require approval, destination does
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => true]);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Outgoing transfer from A to B (sender is initiator)
        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Transfer should be pending, awaiting receiver approval
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'is_trusted_transfer' => true,
        ]);

        // Sender (initiator) should be auto-approved
        $transfer = Transfer::latest()->first();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNull($transfer->receiver_approved_at);
    }

    public function test_incoming_trusted_transfer_initiator_is_receiver(): void
    {
        $user = User::factory()->create();
        // Both require approval
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => true]);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationB->items()->create([
            'name' => 'Remote Item',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Incoming transfer to A from B (receiver is initiator)
        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'incoming',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);

        // Transfer should be pending, awaiting sender approval
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'is_trusted_transfer' => true,
        ]);

        // Receiver (initiator) should be auto-approved, sender should not
        $transfer = Transfer::latest()->first();
        $this->assertNull($transfer->sender_approved_at);
        $this->assertNotNull($transfer->receiver_approved_at);
    }

    public function test_trusted_transfer_auto_approves_when_neither_requires_approval(): void
    {
        $user = User::factory()->create();
        // Neither requires approval
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => false]);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Transfer should be auto-approved
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'is_trusted_transfer' => true,
        ]);

        // Both should be approved
        $transfer = Transfer::latest()->first();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNotNull($transfer->receiver_approved_at);
    }

    public function test_cannot_create_transfer_exceeding_available_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $locationA->users()->attach($user, ['role' => 'admin']);
        $locationB->users()->attach($user, ['role' => 'admin']);

        $this->createTrustRelationship($locationA, $locationB);

        // Create item with 10 units
        $item = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 10,
        ]);

        // Try to create transfer for 15 units (more than available)
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 15,
            'transfer_type' => 'permanent',
        ]);

        $response->assertSessionHasErrors('quantity');
        $this->assertEquals(0, Transfer::count());
    }

    public function test_cannot_create_adhoc_transfer_exceeding_available_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);

        $locationA->users()->attach($user, ['role' => 'admin']);

        // Create item with 5 units
        $item = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 5,
        ]);

        // Try to create ad-hoc transfer for 10 units (more than available)
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'use_pairing_code' => true,
            'item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
        ]);

        $response->assertSessionHasErrors('quantity');
        $this->assertEquals(0, Transfer::count());
    }

    public function test_cannot_approve_transfer_exceeding_available_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $locationA->users()->attach($user, ['role' => 'admin']);
        $locationB->users()->attach($user, ['role' => 'admin']);

        $this->createTrustRelationship($locationA, $locationB);

        // Create item with 10 units
        $item = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 10,
        ]);

        // Create transfer for 8 units
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 8,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 8,
            'transfer_type' => 'permanent',
        ]);

        // Reduce available quantity to 5 (e.g., by checking out 5 units)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now(),
        ]);

        // Refresh item to get updated available_quantity
        $item->refresh();
        $this->assertEquals(5, $item->available_quantity);

        // Try to approve 8 units (more than the 5 available)
        $response = $this->actingAs($user)->post(route('locations.transfers.approve', [$locationA, $transfer]), [
            'quantity_approved' => 8,
        ]);

        $response->assertSessionHasErrors('quantity_approved');
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);
    }

    public function test_cannot_sender_approve_adhoc_transfer_exceeding_available_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);

        $locationA->users()->attach($user, ['role' => 'admin']);
        $locationB->users()->attach($user, ['role' => 'admin']);

        // Create item with 10 units
        $item = Item::factory()->create([
            'location_id' => $locationA->id,
            'quantity_on_hand' => 10,
        ]);

        // Create ad-hoc transfer for 8 units
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 8,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => false,
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 8,
            'transfer_type' => 'permanent',
        ]);

        // Reduce available quantity to 5 (e.g., by checking out 5 units)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now(),
        ]);

        // Refresh item to get updated available_quantity
        $item->refresh();
        $this->assertEquals(5, $item->available_quantity);

        // Try to sender approve (which would auto-complete the transfer)
        $response = $this->actingAs($user)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertSessionHasErrors('error');
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);
        $this->assertNull($transfer->sender_approved_at);
    }

    public function test_cannot_sender_approve_before_receiver_joins(): void
    {
        $userA = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($userA, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer (destination not yet set)
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null, // Receiver hasn't joined yet
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Try to approve as sender before receiver joins - should fail
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertSessionHasErrors('error');
        $this->assertStringContainsString('until the receiver has joined', session('errors')->first('error'));

        // Verify sender_approved_at was not set
        $transfer->refresh();
        $this->assertNull($transfer->sender_approved_at);
    }

    public function test_cannot_receiver_approve_before_sender_joins(): void
    {
        $userB = User::factory()->create();
        $locationB = Location::factory()->create();
        $locationB->addUser($userB, 'admin');

        // Create receiver-initiated ad-hoc transfer (source not yet set)
        $transfer = Transfer::create([
            'source_location_id' => null, // Sender hasn't joined yet
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        // Note: No TransferItem yet since sender hasn't joined

        // Try to approve as receiver before sender joins - should fail
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertSessionHasErrors('error');
        $this->assertStringContainsString('until the sender has joined', session('errors')->first('error'));

        // Verify receiver_approved_at was not set
        $transfer->refresh();
        $this->assertNull($transfer->receiver_approved_at);
    }

    public function test_unauthenticated_user_can_view_join_link_and_stores_intended_url(): void
    {
        $locationA = Location::factory()->create();
        $userA = User::factory()->create();
        $locationA->addUser($userA, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Unauthenticated user accesses join link
        $response = $this->get(route('transfers.join-by-token', $joinToken));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Transfers/JoinByToken')
            ->has('transfer')
            ->where('isAuthenticated', false)
        );

        // Verify intended URL was stored in session
        $this->assertEquals(
            route('transfers.join-by-token', $joinToken),
            session('url.intended')
        );
    }

    public function test_authenticated_user_with_single_location_auto_redirects_to_join_form(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin'); // userB has only one location

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Authenticated user with single location accesses join link
        $response = $this->actingAs($userB)->get(route('transfers.join-by-token', $joinToken));

        // Should redirect to the join form for their location with token in session
        $response->assertRedirect(route('locations.transfers.join', $locationB->id));
        $this->assertEquals($joinToken, session('token'));
    }

    public function test_authenticated_user_with_multiple_locations_sees_location_selection(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationC = Location::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');
        $locationC->addUser($userB, 'admin'); // userB has multiple locations

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Authenticated user with multiple locations accesses join link
        $response = $this->actingAs($userB)->get(route('transfers.join-by-token', $joinToken));

        // Should show location selection page
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Transfers/JoinByToken')
            ->has('transfer')
            ->where('isAuthenticated', true)
            ->has('userLocations', 2) // Should have 2 locations
        );
    }

    public function test_expired_token_shows_error_for_unauthenticated_user(): void
    {
        $locationA = Location::factory()->create();
        $userA = User::factory()->create();
        $locationA->addUser($userA, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer with expired token
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $expiredToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->subMinutes(5), // Expired
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Unauthenticated user accesses expired join link
        $response = $this->get(route('transfers.join-by-token', $expiredToken));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Transfers/JoinByToken')
            ->where('error', 'Invalid or expired transfer link.')
            ->where('transfer', null)
        );
    }
}
