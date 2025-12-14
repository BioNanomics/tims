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
            'transfer_type' => 'permanent',
            'is_trusted_transfer' => true,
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

        // Ad-hoc transfers are created with pending status, pairing code, and null destination
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => null, // Destination unknown until receiver joins
            'quantity_requested' => 5,
            'status' => 'pending',
            'is_trusted_transfer' => false,
        ]);

        // Verify pairing code was generated
        $transfer = \App\Models\Transfer::where('source_location_id', $locationA->id)
            ->whereNull('destination_location_id')
            ->first();
        $this->assertNotNull($transfer);
        $this->assertNotNull($transfer->pairing_code);
        $this->assertEquals(6, strlen($transfer->pairing_code));
        $this->assertNotNull($transfer->pairing_code_expires_at);
        $this->assertNotNull($transfer->sender_approved_at); // Sender auto-approves when initiating outgoing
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
            'transfer_type' => 'permanent',
            'is_trusted_transfer' => true,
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
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'ABC123',
            'pairing_code_expires_at' => now()->addMinutes(30),
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Sender approves
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved', // Both parties approved
        ]);
        $this->assertNotNull($transfer->fresh()->sender_approved_at);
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
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'XYZ789',
            'pairing_code_expires_at' => now()->addMinutes(30),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Receiver approves
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved', // Both parties approved
        ]);
        $this->assertNotNull($transfer->fresh()->receiver_approved_at);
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

        // Create ad-hoc transfer with pairing code
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'JOIN99',
            'pairing_code_expires_at' => now()->addMinutes(30),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Receiver joins with pairing code
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'pairing_code' => 'JOIN99',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved', // Both parties approved after join
        ]);
        $this->assertNotNull($transfer->fresh()->receiver_approved_at);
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

        // Create ad-hoc transfer with expired pairing code
        $transfer = \App\Models\Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'EXPIRD',
            'pairing_code_expires_at' => now()->subMinutes(5), // Expired
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Try to join with expired code
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'pairing_code' => 'EXPIRD',
        ]);

        $response->assertSessionHasErrors('pairing_code');
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'pending', // Still pending
        ]);
    }

    public function test_pairing_code_generation_format(): void
    {
        // Test that pairing codes are 6 characters and don't contain confusing characters
        for ($i = 0; $i < 10; $i++) {
            $code = \App\Models\Transfer::generatePairingCode();
            $this->assertEquals(6, strlen($code));
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]+$/', $code);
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
        $this->assertNotNull($transfer->pairing_code);
        $this->assertNotNull($transfer->receiver_approved_at); // Receiver auto-approves when initiating incoming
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
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 0,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'TESTCD',
            'pairing_code_expires_at' => now()->addMinutes(30),
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        // Sender joins with item selection
        $response = $this->actingAs($userA)->post(route('locations.transfers.join.submit', $locationA), [
            'pairing_code' => 'TESTCD',
            'item_id' => $item->id,
            'quantity' => 5,
        ]);

        $response->assertRedirect();

        // Transfer should now have source set and be approved (both parties approved)
        $transfer->refresh();
        $this->assertEquals($locationA->id, $transfer->source_location_id);
        $this->assertEquals($locationB->id, $transfer->destination_location_id);
        $this->assertEquals(5, $transfer->quantity_requested);
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->sender_approved_at);

        // Transfer item should be created
        $this->assertDatabaseHas('transfer_items', [
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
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
            'transfer_type' => 'permanent',
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'pairing_code' => 'TESTCD',
            'pairing_code_expires_at' => now()->addMinutes(30),
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
        ]);

        // Receiver joins (no item selection needed)
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'pairing_code' => 'TESTCD',
        ]);

        $response->assertRedirect();

        // Transfer should now have destination set and be approved
        $transfer->refresh();
        $this->assertEquals($locationA->id, $transfer->source_location_id);
        $this->assertEquals($locationB->id, $transfer->destination_location_id);
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->receiver_approved_at);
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
}
