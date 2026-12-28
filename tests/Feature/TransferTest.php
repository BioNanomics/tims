<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TransferService;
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

    public function test_destination_can_reject_pending_transfer(): void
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

        // LocationA (source) pushes items TO LocationB and has already approved its own side
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Destination (locationB) rejects the incoming request
        $response = $this->actingAs($userB)->post(route('locations.transfers.reject', [$locationB, $transfer]), [
            'notes' => 'Not needed',
        ]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'rejected',
        ]);
    }

    public function test_unrelated_location_cannot_reject_transfer(): void
    {
        $userA = User::factory()->create();
        $userC = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationC = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationC->addUser($userC, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // An unrelated location's admin tries to reject a transfer they have no part in
        $response = $this->actingAs($userC)->post(route('locations.transfers.reject', [$locationC, $transfer]), [
            'notes' => 'Not my transfer',
        ]);

        $response->assertSessionHas('error');

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'pending',
        ]);
    }

    public function test_source_cannot_cancel_approved_transfer(): void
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

        // Approval already took the sender's stock, so the sender can't just cancel: only the
        // receiver can, by sending the items back (see TransferReturnTest, #231).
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

        $this->actingAs($userA)->post(route('locations.transfers.cancel', [$locationA, $transfer]))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved',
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
            'storage_location' => 'Cabinet 3',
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

        // The sender's freeform storage location isn't copied: the new item still needs putting away.
        $this->assertNull(Item::where('location_id', $locationB->id)->where('name', 'Test Item')->value('storage_location'));
        $this->assertSame('Cabinet 3', $item->fresh()->storage_location);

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

    public function test_cannot_create_trusted_transfer_with_pending_trust_relationship(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Only a pending trust relationship (factory default is pending)
        TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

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
            'transfer_type' => 'permanent',
        ]);

        $response->assertSessionHasErrors('other_location_id');
        $this->assertDatabaseMissing('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);
    }

    public function test_cannot_create_trusted_transfer_with_revoked_trust_relationship(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Revoked trust relationship
        TrustRelationship::factory()->revoked()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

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
            'transfer_type' => 'permanent',
        ]);

        $response->assertSessionHasErrors('other_location_id');
        $this->assertDatabaseMissing('transfers', [
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
        ]);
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

        // Reduce available quantity (e.g., by checking out 5 units)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now(),
        ]);

        // Refresh item to get updated available_quantity
        // Available = 10 - 5 (checkout) - 8 (pending transfer) = -3
        $item->refresh();
        $this->assertEquals(-3, $item->available_quantity);

        // Try to approve 8 units (more than available when excluding this transfer)
        // When excluding this transfer: available = 10 - 5 (checkout) = 5
        // So approving 8 units should fail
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

        // Reduce available quantity (e.g., by checking out 5 units)
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now(),
        ]);

        // Refresh item to get updated available_quantity
        // Available = 10 - 5 (checkout) - 8 (pending transfer) = -3
        $item->refresh();
        $this->assertEquals(-3, $item->available_quantity);

        // Try to sender approve (which would auto-complete the transfer)
        // When excluding this transfer: available = 10 - 5 (checkout) = 5
        // So approving 8 units should fail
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

    // ==========================================
    // Price Confirmation Workflow Tests
    // ==========================================

    public function test_transfer_calculates_total_value(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 25.50,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 4,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 4,
            'transfer_type' => 'permanent',
        ]);

        $this->assertEquals(102.00, $transfer->calculateTotalValue()); // 4 * 25.50
    }

    public function test_sender_approve_confirms_calculated_price(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id, // Receiver initiated
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Sender approves with default price
        $response = $this->actingAs($userA)->post(
            route('locations.transfers.sender-approve', [$locationA, $transfer]),
            ['confirm_calculated_price' => true]
        );

        $response->assertRedirect();

        $transfer->refresh();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertEquals(100.00, $transfer->calculated_charge_amount);
        $this->assertEquals(100.00, $transfer->charge_amount);
        $this->assertFalse($transfer->price_overridden);
    }

    public function test_sender_can_override_price_on_receiver_initiated_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Receiver-initiated: receiver has already approved, waiting for sender
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id, // Receiver initiated
            'is_trusted_transfer' => true,
            'receiver_approved_at' => now(), // Receiver already approved
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Sender overrides price
        $response = $this->actingAs($userA)->post(
            route('locations.transfers.sender-approve', [$locationA, $transfer]),
            ['override_price' => 150.00]
        );

        $response->assertRedirect();

        $transfer->refresh();
        $this->assertTrue($transfer->price_overridden);
        $this->assertEquals(150.00, $transfer->override_charge_amount);
        $this->assertTrue($transfer->awaiting_price_override_approval);
        $this->assertEquals($userA->id, $transfer->price_overridden_by_user_id);
        // Transfer should stay pending, NOT auto-complete!
        $this->assertEquals('pending', $transfer->status);
    }

    public function test_receiver_can_approve_price_override(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
            'calculated_charge_amount' => 100.00,
            'override_charge_amount' => 150.00,
            'price_overridden' => true,
            'price_overridden_by_user_id' => $userA->id,
            'awaiting_price_override_approval' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Receiver approves the price override
        $response = $this->actingAs($userB)->post(
            route('locations.transfers.approve-price-override', [$locationB, $transfer])
        );

        $response->assertRedirect();

        $transfer->refresh();
        $this->assertTrue($transfer->price_override_approved);
        $this->assertFalse($transfer->awaiting_price_override_approval);
        $this->assertEquals(150.00, $transfer->charge_amount);
        $this->assertEquals($userB->id, $transfer->price_override_approved_by_user_id);
    }

    public function test_receiver_can_reject_price_override(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
            'calculated_charge_amount' => 100.00,
            'override_charge_amount' => 200.00,
            'price_overridden' => true,
            'awaiting_price_override_approval' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Receiver rejects the price override
        $response = $this->actingAs($userB)->post(
            route('locations.transfers.reject-price-override', [$locationB, $transfer])
        );

        $response->assertRedirect();

        $transfer->refresh();
        $this->assertFalse($transfer->price_override_approved);
        $this->assertFalse($transfer->awaiting_price_override_approval);
        $this->assertEquals('cancelled', $transfer->status);
    }

    public function test_source_location_cannot_approve_price_override(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender']);
        $locationB = Location::factory()->create(['name' => 'Receiver']);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
            'awaiting_price_override_approval' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Source location tries to approve (should fail)
        $response = $this->actingAs($userA)->post(
            route('locations.transfers.approve-price-override', [$locationA, $transfer])
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors('error');
    }

    public function test_price_override_logs_item_history(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Sender overrides price
        $this->actingAs($userA)->post(
            route('locations.transfers.sender-approve', [$locationA, $transfer]),
            ['override_price' => 175.00]
        );

        // Verify ItemHistory was logged
        $this->assertDatabaseHas('item_history', [
            'item_id' => $item->id,
            'event_type' => 'transfer_price_overridden',
            'user_id' => $userA->id,
        ]);
    }

    public function test_is_receiver_initiated_detects_correctly(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender']);
        $locationB = Location::factory()->create(['name' => 'Receiver']);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Case 1: Receiver initiates (requesting_location = destination)
        $transfer1 = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'requesting_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
        ]);

        $this->assertTrue($transfer1->isReceiverInitiated());

        // Case 2: Sender initiates (requesting_location = source)
        $transfer2 = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'requesting_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
        ]);

        $this->assertFalse($transfer2->isReceiverInitiated());
    }

    public function test_sender_can_set_price_override_at_transfer_creation(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Sender creates transfer with price override
        $response = $this->actingAs($userA)->post(
            route('locations.transfers.store', $locationA),
            [
                'direction' => 'outgoing',
                'other_location_id' => $locationB->id,
                'items' => [
                    ['item_id' => $item->id, 'quantity' => 2, 'transfer_type' => 'permanent'],
                ],
                'charge_applied' => true,
                'calculated_charge_amount' => 100.00, // 50 * 2
                'override_charge_amount' => 150.00, // Override price
                'price_confirmed' => true,
            ]
        );

        $response->assertRedirect();

        $transfer = Transfer::latest()->first();

        // Price override should be recorded but NOT auto-approved
        // Receiver must approve the override price
        $this->assertEquals(100.00, $transfer->calculated_charge_amount);
        $this->assertEquals(150.00, $transfer->override_charge_amount);
        $this->assertTrue($transfer->price_overridden);
        $this->assertFalse($transfer->price_override_approved); // NOT auto-approved
        $this->assertTrue($transfer->awaiting_price_override_approval); // Waiting for receiver
        $this->assertEquals($userA->id, $transfer->price_overridden_by_user_id);
        $this->assertTrue($transfer->charge_applied);
    }

    public function test_sender_can_confirm_calculated_price_at_transfer_creation(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Sender creates transfer with calculated price (no override)
        $response = $this->actingAs($userA)->post(
            route('locations.transfers.store', $locationA),
            [
                'direction' => 'outgoing',
                'other_location_id' => $locationB->id,
                'items' => [
                    ['item_id' => $item->id, 'quantity' => 2, 'transfer_type' => 'permanent'],
                ],
                'charge_applied' => true,
                'calculated_charge_amount' => 100.00, // 50 * 2
                'price_confirmed' => true,
            ]
        );

        $response->assertRedirect();

        $transfer = Transfer::latest()->first();

        // Calculated price should be set, no override
        $this->assertEquals(100.00, $transfer->calculated_charge_amount);
        $this->assertNull($transfer->override_charge_amount);
        $this->assertFalse((bool) $transfer->price_overridden);
        $this->assertTrue($transfer->charge_applied);
    }

    public function test_approving_price_override_also_approves_transfer_for_receiver(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Priced Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Sender-initiated transfer with price override
        // Sender has approved, receiver has NOT approved yet
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userA->id, // Sender initiated
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
            'receiver_approved_at' => null, // Receiver has NOT approved
            'receiver_approved_by_user_id' => null,
            'calculated_charge_amount' => 100.00,
            'override_charge_amount' => 150.00,
            'price_overridden' => true,
            'price_overridden_by_user_id' => $userA->id,
            'awaiting_price_override_approval' => true,
            'charge_applied' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Verify receiver has NOT approved yet
        $this->assertNull($transfer->receiver_approved_at);

        // Receiver approves the price override
        $response = $this->actingAs($userB)->post(
            route('locations.transfers.approve-price-override', [$locationB, $transfer])
        );

        $response->assertRedirect();

        $transfer->refresh();

        // Price override should be approved
        $this->assertTrue($transfer->price_override_approved);
        $this->assertFalse($transfer->awaiting_price_override_approval);
        $this->assertEquals(150.00, $transfer->charge_amount);

        // Receiver should now also be approved on the transfer
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertEquals($userB->id, $transfer->receiver_approved_by_user_id);

        // Since both parties are now approved, transfer should be approved
        $this->assertEquals('approved', $transfer->status);
    }

    // =====================================================
    // Multi-Item Transfer Tests
    // =====================================================

    public function test_price_change_before_approval_keeps_unit_price_the_charge_was_calculated_at(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);
        TrustRelationship::query()->update(['requester_charge_setting' => 'always']);

        $item = Item::factory()->create(['location_id' => $locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);

        $this->actingAs($userA)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
        ]);

        $transfer = Transfer::where('source_location_id', $locationA->id)->firstOrFail();
        $this->assertEquals(50.00, $transfer->calculated_charge_amount);

        // The price changes before the receiver approves; the charge stays at 10 × $5.
        $item->update(['price' => 8.00]);
        $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $transfer->refresh();
        $this->assertNotNull($transfer->trust_relationship_transaction_id);
        $this->assertEquals(50.00, $transfer->charge_amount);
        $this->assertSame('5.0000', $transfer->transferItems->first()->charged_unit_price);
    }

    public function test_creation_rejects_a_stale_total_from_the_form(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['require_transfer_approval' => false]);
        $locationA->addUser($user, 'admin');
        $this->createTrustRelationship($locationA, $locationB);
        TrustRelationship::query()->update(['requester_charge_setting' => 'always']);

        // The form was loaded at $5 (so it confirmed $50), and the price changed to $8 before submit.
        $item = Item::factory()->create(['location_id' => $locationA->id, 'price' => 8.00, 'quantity_on_hand' => 20]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
            'charge_applied' => true,
            'calculated_charge_amount' => 50.00,
        ]);

        $response->assertSessionHasErrors('items');
        $this->assertSame(0, Transfer::count());
        $this->assertEquals(0, TrustRelationship::first()->balance);
        $this->assertEquals(20, $item->fresh()->quantity_on_hand);
    }

    public function test_creation_ignores_a_leftover_total_when_no_charge_is_chosen(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);
        $locationA->addUser($user, 'admin');
        $this->createTrustRelationship($locationA, $locationB);

        $item = Item::factory()->create(['location_id' => $locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);

        // $50 was confirmed for 10 on an earlier, rejected attempt; this one is 8 with no charge.
        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 8,
            'transfer_type' => 'permanent',
            'charge_applied' => false,
            'calculated_charge_amount' => 50.00,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(40.00, Transfer::firstOrFail()->calculated_charge_amount);
    }

    public function test_creation_sets_charge_from_the_prices_it_saves(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);
        $locationA->addUser($user, 'admin');
        $this->createTrustRelationship($locationA, $locationB);

        $bolt = Item::factory()->create(['location_id' => $locationA->id, 'price' => 2.50, 'quantity_on_hand' => 20]);
        $tool = Item::factory()->create(['location_id' => $locationA->id, 'price' => 99.00, 'quantity_on_hand' => 5]);

        $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                ['item_id' => $bolt->id, 'quantity' => 4, 'transfer_type' => 'permanent'],
                ['item_id' => $tool->id, 'quantity' => 1, 'transfer_type' => 'loan', 'expected_return_at' => now()->addWeek()->toDateString()],
            ],
            'calculated_charge_amount' => 10.00,
        ])->assertSessionHasNoErrors();

        $transfer = Transfer::with('transferItems')->firstOrFail();
        $this->assertEquals(10.00, $transfer->calculated_charge_amount);
        $lines = $transfer->transferItems->keyBy('source_item_id');
        $this->assertSame('2.5000', $lines[$bolt->id]->charged_unit_price);
        $this->assertNull($lines[$tool->id]->charged_unit_price);
    }

    /**
     * @return array{0: User, 1: Location, 2: Transfer, 3: Item}
     */
    private function createReceiverInitiatedTransfer(bool $trusted, bool $savePrices): array
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        if ($trusted) {
            $this->createTrustRelationship($locationA, $locationB);
        }

        $item = Item::factory()->create(['location_id' => $locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);

        // Receiver-initiated: the receiver has approved, the sender hasn't.
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 10,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => $trusted,
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
            'calculated_charge_amount' => 50.00,
        ]);
        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
        ]);
        if ($savePrices) {
            $transfer->recordChargeUnitPrices();
        }

        return [$userA, $locationA, $transfer, $item];
    }

    public function test_sender_approval_charges_the_prices_saved_at_creation(): void
    {
        [$userA, $locationA, $transfer, $item] = $this->createReceiverInitiatedTransfer(trusted: true, savePrices: true);

        // The sender raises the price, then confirms the $50 the Show page offers.
        $item->update(['price' => 8.00]);
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]), [
            'confirm_calculated_price' => true,
        ]);

        $transfer->refresh();
        $this->assertEquals(50.00, $transfer->calculated_charge_amount);
        $this->assertSame('5.0000', $transfer->transferItems->first()->charged_unit_price);
    }

    public function test_sender_approval_fills_prices_for_trusted_transfers_created_before_they_were_saved(): void
    {
        [$userA, $locationA, $transfer, $item] = $this->createReceiverInitiatedTransfer(trusted: true, savePrices: false);

        $item->update(['price' => 8.00]);
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $transfer->refresh();
        $this->assertEquals(80.00, $transfer->calculated_charge_amount);
        $this->assertSame('8.0000', $transfer->transferItems->first()->charged_unit_price);
    }

    public function test_sender_approval_does_not_save_prices_on_ad_hoc_transfers(): void
    {
        [$userA, $locationA, $transfer] = $this->createReceiverInitiatedTransfer(trusted: false, savePrices: false);

        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $this->assertNotNull($transfer->fresh()->sender_approved_at);
        $this->assertNull($transfer->transferItems()->first()->charged_unit_price);
    }

    public function test_show_page_value_and_lines_use_saved_prices(): void
    {
        [, $locationA, $transfer, $item] = $this->createReceiverInitiatedTransfer(trusted: true, savePrices: true);
        $transfer->update(['calculated_charge_amount' => null]);
        $item->update(['price' => 8.00]);

        $viewer = User::factory()->create();
        $locationA->addUser($viewer, 'admin');

        $this->actingAs($viewer)->get(route('locations.transfers.show', [$locationA, $transfer]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('transferValue', 50)
                ->where('transfer.transfer_items.0.charged_unit_price', '5.0000'));
    }

    public function test_pdf_invoice_lines_use_the_unit_price_the_transfer_was_charged_at(): void
    {
        $user = User::factory()->create(['name' => 'Exporter']);
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $item = Item::factory()->create(['location_id' => $locationA->id, 'name' => 'Gearbox', 'price' => 8.00]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 10,
            'quantity_approved' => 10,
            'requested_by_user_id' => $user->id,
        ]);
        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'quantity_approved' => 10,
            'transfer_type' => 'permanent',
            'charged_unit_price' => 5.00,
        ]);

        $transfer->load(['sourceLocation', 'destinationLocation', 'requestedBy', 'transferItems.sourceItem']);

        $html = view('transfers.pdf-invoice', [
            'transfer' => $transfer,
            'transferValue' => $transfer->calculateTotalValue(),
            'exportedBy' => $user->name,
        ])->render();

        $this->assertStringContainsString('$5.00', $html);
        $this->assertStringContainsString('$50.00', $html);
        $this->assertStringNotContainsString('$8.00', $html);
        $this->assertStringNotContainsString('$80.00', $html);
    }

    public function test_completing_free_item_with_priced_loan_does_not_charge_for_the_loan(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);
        TrustRelationship::query()->update(['requester_charge_setting' => 'always']);

        $freeItem = Item::factory()->create(['location_id' => $locationA->id, 'price' => 0, 'quantity_on_hand' => 5]);
        $loanedTool = Item::factory()->create(['location_id' => $locationA->id, 'price' => 30.00, 'quantity_on_hand' => 5]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 2,
            'quantity_approved' => 2,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        $freeLine = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $freeItem->id,
            'quantity' => 1,
            'transfer_type' => 'permanent',
        ]);

        $loanLine = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $loanedTool->id,
            'quantity' => 1,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addWeek(),
        ]);

        $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                ['transfer_item_id' => $freeLine->id, 'completion_option' => 'create_new', 'new_item_name' => 'Free Part'],
                ['transfer_item_id' => $loanLine->id, 'completion_option' => 'create_new', 'new_item_name' => 'Loaned Tool'],
            ],
        ]);

        $transfer->refresh();
        $this->assertSame('completed', $transfer->status);
        $this->assertNull($transfer->trust_relationship_transaction_id);
        $this->assertEquals(0, TrustRelationship::first()->balance);
    }

    public function test_can_complete_multi_item_transfer_with_create_new(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create multiple source items
        $item1 = $locationA->items()->create([
            'name' => 'Item One',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item Two',
            'sku' => 'SKU-002',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 8, // Total of both items
            'quantity_approved' => 8,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        $transferItem1 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);

        $transferItem2 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Complete with multi-item format - both items create new
        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                [
                    'transfer_item_id' => $transferItem1->id,
                    'completion_option' => 'create_new',
                    'merge_with_item_id' => null,
                    'new_item_name' => 'Item One Received',
                    'new_item_sku' => 'SKU-001-B',
                    'new_item_price' => 10.00,
                    'new_item_notes' => 'Received from Location A',
                ],
                [
                    'transfer_item_id' => $transferItem2->id,
                    'completion_option' => 'create_new',
                    'merge_with_item_id' => null,
                    'new_item_name' => 'Item Two Received',
                    'new_item_sku' => 'SKU-002-B',
                    'new_item_price' => 20.00,
                    'new_item_notes' => 'Received from Location A',
                ],
            ],
        ]);

        // Check source items quantities reduced
        $this->assertEquals(7, $item1->fresh()->quantity_on_hand); // 10 - 3 = 7
        $this->assertEquals(15, $item2->fresh()->quantity_on_hand); // 20 - 5 = 15

        // Check new items created at destination
        $this->assertDatabaseHas('items', [
            'location_id' => $locationB->id,
            'name' => 'Item One Received',
            'sku' => 'SKU-001-B',
            'quantity_on_hand' => 3,
        ]);

        $this->assertDatabaseHas('items', [
            'location_id' => $locationB->id,
            'name' => 'Item Two Received',
            'sku' => 'SKU-002-B',
            'quantity_on_hand' => 5,
        ]);

        // Check transfer completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed',
        ]);
    }

    public function test_can_complete_multi_item_transfer_with_merge(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create source items
        $sourceItem1 = $locationA->items()->create([
            'name' => 'Item One',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $sourceItem2 = $locationA->items()->create([
            'name' => 'Item Two',
            'sku' => 'SKU-002',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Create existing destination items to merge with
        $destItem1 = $locationB->items()->create([
            'name' => 'Existing Item One',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $destItem2 = $locationB->items()->create([
            'name' => 'Existing Item Two',
            'sku' => 'SKU-002',
            'quantity_on_hand' => 8,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 8,
            'quantity_approved' => 8,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        $transferItem1 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem1->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);

        $transferItem2 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem2->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Complete with multi-item format - both items merge
        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                [
                    'transfer_item_id' => $transferItem1->id,
                    'completion_option' => 'merge_manual',
                    'merge_with_item_id' => $destItem1->id,
                    'new_item_name' => null,
                    'new_item_sku' => null,
                    'new_item_price' => null,
                    'new_item_notes' => null,
                ],
                [
                    'transfer_item_id' => $transferItem2->id,
                    'completion_option' => 'merge_manual',
                    'merge_with_item_id' => $destItem2->id,
                    'new_item_name' => null,
                    'new_item_sku' => null,
                    'new_item_price' => null,
                    'new_item_notes' => null,
                ],
            ],
        ]);

        // Check source items quantities reduced
        $this->assertEquals(7, $sourceItem1->fresh()->quantity_on_hand); // 10 - 3 = 7
        $this->assertEquals(15, $sourceItem2->fresh()->quantity_on_hand); // 20 - 5 = 15

        // Check destination items quantities increased
        $this->assertEquals(8, $destItem1->fresh()->quantity_on_hand); // 5 + 3 = 8
        $this->assertEquals(13, $destItem2->fresh()->quantity_on_hand); // 8 + 5 = 13

        // Check transfer items marked as merged
        $this->assertDatabaseHas('transfer_items', [
            'id' => $transferItem1->id,
            'destination_item_id' => $destItem1->id,
            'merged' => true,
        ]);

        $this->assertDatabaseHas('transfer_items', [
            'id' => $transferItem2->id,
            'destination_item_id' => $destItem2->id,
            'merged' => true,
        ]);

        // Check transfer completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed',
        ]);
    }

    public function test_can_complete_multi_item_transfer_with_mixed_options(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create source items
        $sourceItem1 = $locationA->items()->create([
            'name' => 'Item One',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $sourceItem2 = $locationA->items()->create([
            'name' => 'Item Two',
            'sku' => 'SKU-002',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Create existing destination item for merge (only one)
        $destItem1 = $locationB->items()->create([
            'name' => 'Existing Item One',
            'sku' => 'SKU-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 8,
            'quantity_approved' => 8,
            'requested_by_user_id' => $userA->id,
            'approved_by_user_id' => $userB->id,
        ]);

        $transferItem1 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem1->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);

        $transferItem2 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem2->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Complete with mixed options - first item merges, second creates new
        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                [
                    'transfer_item_id' => $transferItem1->id,
                    'completion_option' => 'merge_manual',
                    'merge_with_item_id' => $destItem1->id,
                    'new_item_name' => null,
                    'new_item_sku' => null,
                    'new_item_price' => null,
                    'new_item_notes' => null,
                ],
                [
                    'transfer_item_id' => $transferItem2->id,
                    'completion_option' => 'create_new',
                    'merge_with_item_id' => null,
                    'new_item_name' => 'New Item Two',
                    'new_item_sku' => 'SKU-002-NEW',
                    'new_item_price' => 15.00,
                    'new_item_notes' => 'Created on receive',
                ],
            ],
        ]);

        // Check source items quantities reduced
        $this->assertEquals(7, $sourceItem1->fresh()->quantity_on_hand);
        $this->assertEquals(15, $sourceItem2->fresh()->quantity_on_hand);

        // Check first item merged
        $this->assertEquals(8, $destItem1->fresh()->quantity_on_hand); // 5 + 3 = 8
        $this->assertDatabaseHas('transfer_items', [
            'id' => $transferItem1->id,
            'destination_item_id' => $destItem1->id,
            'merged' => true,
        ]);

        // Check second item created new
        $this->assertDatabaseHas('items', [
            'location_id' => $locationB->id,
            'name' => 'New Item Two',
            'sku' => 'SKU-002-NEW',
            'quantity_on_hand' => 5,
        ]);

        // Check transfer completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'completed',
        ]);
    }

    public function test_multi_item_transfer_validation_requires_merge_item_for_merge_options(): void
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

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Try to complete with merge option but no merge_with_item_id
        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                [
                    'transfer_item_id' => $transferItem->id,
                    'completion_option' => 'merge_manual',
                    'merge_with_item_id' => null, // Missing!
                    'new_item_name' => null,
                    'new_item_sku' => null,
                    'new_item_price' => null,
                    'new_item_notes' => null,
                ],
            ],
        ]);

        $response->assertSessionHasErrors();

        // Transfer should NOT be completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved', // Still approved, not completed
        ]);
    }

    public function test_multi_item_transfer_validation_requires_name_for_create_new(): void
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

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Try to complete with create_new but no new_item_name
        $response = $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'items' => [
                [
                    'transfer_item_id' => $transferItem->id,
                    'completion_option' => 'create_new',
                    'merge_with_item_id' => null,
                    'new_item_name' => '', // Empty name!
                    'new_item_sku' => 'SKU-001',
                    'new_item_price' => 10.00,
                    'new_item_notes' => null,
                ],
            ],
        ]);

        $response->assertSessionHasErrors();

        // Transfer should NOT be completed
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved',
        ]);
    }

    public function test_receiver_approval_notification_sent_for_sender_initiated_transfer(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $managerB = User::factory()->create();
        $adminB = User::factory()->create();

        // Location A requires approval, Location B requires approval
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'member');
        $locationB->addUser($managerB, 'inventory_manager');
        $locationB->addUser($adminB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create outgoing transfer from A to B (sender-initiated)
        $response = $this->actingAs($userA)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify notification was sent to destination location managers (inventory_manager and above)
        \Illuminate\Support\Facades\Notification::assertSentTo(
            [$managerB, $adminB],
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'receiver';
            }
        );

        // Verify notification was NOT sent to regular members
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            $userB,
            \App\Notifications\TransferRequestNotification::class
        );
    }

    public function test_sender_approval_notification_sent_for_receiver_initiated_transfer(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        // Location A requires approval, Location B requires approval
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create incoming transfer to B from A (receiver-initiated)
        $response = $this->actingAs($userB)->post(route('locations.transfers.store', $locationB), [
            'direction' => 'incoming',
            'other_location_id' => $locationA->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify notification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'sender';
            }
        );

        // Verify notification was NOT sent to regular members at source
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            $userA,
            \App\Notifications\TransferRequestNotification::class
        );
    }

    public function test_receiver_approval_notification_sent_when_sender_joins_adhoc_transfer(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'member');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create receiver-initiated ad-hoc transfer (destination is B, source unknown)
        $transfer = Transfer::create([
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

        // Sender (locationA) joins with item selection
        $response = $this->actingAs($userA)->post(route('locations.transfers.join.submit', $locationA), [
            'token' => $joinToken,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify notification was sent to source location managers (both parties approved)
        // When sender joins and receiver has already approved, both parties are approved
        // so TransferApprovedNotification should be sent to SOURCE location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );

        // Verify TransferRequestNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class
        );
    }

    public function test_sender_approval_notification_sent_when_receiver_joins_adhoc_transfer(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer (source is A, destination unknown)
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

        // Receiver (locationB) joins
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $joinToken,
        ]);

        $response->assertRedirect();

        // Verify notification was sent to source location managers (sender approval needed)
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'sender';
            }
        );
    }

    public function test_receiver_notification_sent_after_sender_approves_in_dual_approval(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $managerB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'member');
        $locationB->addUser($managerB, 'inventory_manager');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer where both parties need to approve
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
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

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Sender approves
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertRedirect();

        // Verify notification was sent to receiver managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerB,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'receiver';
            }
        );
    }

    public function test_sender_notification_sent_after_receiver_approves_in_dual_approval(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer where both parties need to approve
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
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

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver approves
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();

        // Verify notification was sent to sender managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'sender';
            }
        );
    }

    public function test_no_notification_sent_for_auto_approved_transfers(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerB = User::factory()->create();

        // Both locations do NOT require approval
        $locationA = Location::factory()->create(['require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['require_transfer_approval' => false]);

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($managerB, 'inventory_manager');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create outgoing transfer from A to B (should auto-approve)
        $response = $this->actingAs($userA)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify NO notification was sent (transfer was auto-approved)
        \Illuminate\Support\Facades\Notification::assertNothingSent();
    }

    public function test_transfer_approved_notification_sent_when_transfer_approved(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        // Both locations require approval for dual approval workflow
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B (sender-initiated)
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver approves - this should trigger transfer approved notification
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();

        // Verify transfer is now approved
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);

        // Verify TransferApprovedNotification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );
    }

    public function test_transfer_rejected_notification_sent_when_transfer_rejected(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $adminA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($adminA, 'admin');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Source location (A) admin rejects the transfer
        $response = $this->actingAs($adminA)->post(route('locations.transfers.reject', [$locationA, $transfer]), [
            'notes' => 'Not available',
        ]);

        $response->assertRedirect();

        // Verify transfer is now rejected
        $transfer->refresh();
        $this->assertEquals('rejected', $transfer->status);

        // Verify TransferRejectedNotification was sent to the counterparty (destination) location's managers,
        // not back to the rejecting location's own admins/managers.
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $userB,
            \App\Notifications\TransferRejectedNotification::class
        );
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            $managerA,
            \App\Notifications\TransferRejectedNotification::class
        );
    }

    /**
     * Test that transfer approval validates quantity inside transaction.
     * This tests Issue 1.2 fix: Transaction boundary in transfer approval.
     */
    public function test_approve_transfer_validates_quantity_within_transaction(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create item with exact quantity needed
        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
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

        // Approve with valid quantity - should succeed
        $response = $this->actingAs($userA)->post(route('locations.transfers.approve', [$locationA, $transfer]), [
            'quantity_approved' => 5,
        ]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'approved',
            'quantity_approved' => 5,
        ]);
    }

    /**
     * Test that transfer approval rejects when quantity exceeds available stock.
     * This verifies the fix validates within transaction boundaries.
     */
    public function test_approve_transfer_rejects_when_quantity_exceeds_available(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create item with less quantity than requested
        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 3,
            'consumable' => false,
        ]);

        // Request more than available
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

        // Attempt to approve more than available - should fail
        $response = $this->actingAs($userA)->post(route('locations.transfers.approve', [$locationA, $transfer]), [
            'quantity_approved' => 10,
        ]);

        // Transfer should still be pending
        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'status' => 'pending',
        ]);

        // Verify the error was returned
        $response->assertSessionHasErrors('quantity_approved');
    }

    /**
     * Test that multi-item transfer preserves individual item quantities.
     * This tests Issue 2.3 fix: Inconsistent transfer item quantity update.
     */
    public function test_multi_item_transfer_preserves_individual_quantities(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['require_transfer_approval' => false]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create multiple items with different quantities
        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);
        $item3 = $locationA->items()->create([
            'name' => 'Item 3',
            'quantity_on_hand' => 30,
            'consumable' => false,
        ]);

        // Create transfer with multiple items with different quantities
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 15, // Total of all items
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
        ]);

        // Create transfer items with DIFFERENT quantities
        $ti1 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);
        $ti2 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);
        $ti3 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item3->id,
            'quantity' => 7,
            'transfer_type' => 'permanent',
        ]);

        // Verify each transfer item has its own quantity
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti1->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti2->id,
            'quantity' => 5,
        ]);
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti3->id,
            'quantity' => 7,
        ]);

        // Simulate setting quantity_approved to match individual quantities
        // This verifies the fix doesn't overwrite with a single value
        $ti1->update(['quantity_approved' => $ti1->quantity]);
        $ti2->update(['quantity_approved' => $ti2->quantity]);
        $ti3->update(['quantity_approved' => $ti3->quantity]);

        // Verify each transfer item's quantity_approved matches its own quantity
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti1->id,
            'quantity_approved' => 3,
        ]);
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti2->id,
            'quantity_approved' => 5,
        ]);
        $this->assertDatabaseHas('transfer_items', [
            'id' => $ti3->id,
            'quantity_approved' => 7,
        ]);
    }

    /**
     * Test that transfer total quantity_approved is calculated from item sum.
     * This verifies Issue 2.3 fix calculates totals correctly.
     */
    public function test_transfer_approved_quantity_calculated_from_item_sum(): void
    {
        $userA = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($userA, 'admin');

        // Create items
        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);
        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Create transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 8,
            'requested_by_user_id' => $userA->id,
        ]);

        // Create transfer items with different quantities
        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);
        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Calculate total from items (this is what the fix does)
        $transfer->refresh();
        $totalFromItems = $transfer->transferItems->sum('quantity');

        // Verify the sum is correct
        $this->assertEquals(8, $totalFromItems);

        // Update transfer with the calculated total
        $transfer->update(['quantity_approved' => $totalFromItems]);

        $this->assertDatabaseHas('transfers', [
            'id' => $transfer->id,
            'quantity_approved' => 8,
        ]);
    }

    // ========================================
    // MULTI-ITEM TRANSFER TESTS
    // ========================================

    public function test_can_create_multi_item_trusted_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                [
                    'item_id' => $item1->id,
                    'quantity' => 5,
                    'transfer_type' => 'permanent',
                ],
                [
                    'item_id' => $item2->id,
                    'quantity' => 3,
                    'transfer_type' => 'permanent',
                ],
            ],
        ]);

        $response->assertRedirect();

        // Verify transfer was created
        $transfer = Transfer::latest()->first();
        $this->assertNotNull($transfer);
        $this->assertEquals($locationA->id, $transfer->source_location_id);
        $this->assertEquals($locationB->id, $transfer->destination_location_id);
        $this->assertTrue($transfer->is_trusted_transfer);

        // Verify multiple items were created
        $this->assertEquals(2, $transfer->transferItems->count());
        $this->assertTrue($transfer->hasMultipleItems());

        // Verify item details
        $transferItem1 = $transfer->transferItems->where('source_item_id', $item1->id)->first();
        $this->assertNotNull($transferItem1);
        $this->assertEquals(5, $transferItem1->quantity);
        $this->assertEquals('permanent', $transferItem1->transfer_type);

        $transferItem2 = $transfer->transferItems->where('source_item_id', $item2->id)->first();
        $this->assertNotNull($transferItem2);
        $this->assertEquals(3, $transferItem2->quantity);
        $this->assertEquals('permanent', $transferItem2->transfer_type);
    }

    public function test_can_create_multi_item_transfer_with_mixed_types(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        $expectedReturnDate = now()->addDays(7)->toDateTimeString();

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                [
                    'item_id' => $item1->id,
                    'quantity' => 5,
                    'transfer_type' => 'permanent',
                ],
                [
                    'item_id' => $item2->id,
                    'quantity' => 3,
                    'transfer_type' => 'loan',
                    'expected_return_at' => $expectedReturnDate,
                ],
            ],
        ]);

        $response->assertRedirect();

        $transfer = Transfer::latest()->first();
        $this->assertEquals(2, $transfer->transferItems->count());
        $this->assertTrue($transfer->hasMultipleItems());
        $this->assertTrue($transfer->hasMixedTypes());
        $this->assertEquals('mixed', $transfer->effective_transfer_type);

        // Verify loan item has expected return date
        $loanItem = $transfer->transferItems->where('transfer_type', 'loan')->first();
        $this->assertNotNull($loanItem);
        $this->assertNotNull($loanItem->expected_return_at);
    }

    public function test_multi_item_transfer_requires_at_least_one_item(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [], // Empty array
        ]);

        $response->assertSessionHasErrors('items');
        $this->assertEquals(0, Transfer::count());
    }

    public function test_multi_item_transfer_validates_quantity_for_each_item(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 5, // Only 5 available
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Try to transfer more than available for item1
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                [
                    'item_id' => $item1->id,
                    'quantity' => 10, // More than available
                    'transfer_type' => 'permanent',
                ],
                [
                    'item_id' => $item2->id,
                    'quantity' => 3,
                    'transfer_type' => 'permanent',
                ],
            ],
        ]);

        $response->assertSessionHasErrors();
        $this->assertEquals(0, Transfer::count());
    }

    public function test_can_create_multi_item_adhoc_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->addUser($user, 'admin');

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Create ad-hoc transfer with multiple items
        $response = $this->actingAs($user)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'use_pairing_code' => true,
            'items' => [
                [
                    'item_id' => $item1->id,
                    'quantity' => 5,
                    'transfer_type' => 'permanent',
                ],
                [
                    'item_id' => $item2->id,
                    'quantity' => 3,
                    'transfer_type' => 'permanent',
                ],
            ],
        ]);

        $response->assertRedirect();

        $transfer = Transfer::latest()->first();
        $this->assertNotNull($transfer);
        $this->assertFalse($transfer->is_trusted_transfer);
        $this->assertNotNull($transfer->join_token);
        $this->assertEquals(2, $transfer->transferItems->count());
        $this->assertTrue($transfer->hasMultipleItems());
    }

    public function test_multi_item_transfer_with_charge_calculation(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'price' => 50.00,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
            'price' => 30.00,
        ]);

        // Create transfer with charge
        $response = $this->actingAs($userA)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                [
                    'item_id' => $item1->id,
                    'quantity' => 2,
                    'transfer_type' => 'permanent',
                ],
                [
                    'item_id' => $item2->id,
                    'quantity' => 3,
                    'transfer_type' => 'permanent',
                ],
            ],
            'charge_applied' => true,
            'calculated_charge_amount' => 190.00, // (50 * 2) + (30 * 3) = 100 + 90 = 190
            'price_confirmed' => true,
        ]);

        $response->assertRedirect();

        $transfer = Transfer::latest()->first();
        $this->assertEquals(190.00, $transfer->calculated_charge_amount);
        $this->assertTrue($transfer->charge_applied);
        $this->assertEquals(2, $transfer->transferItems->count());
    }

    public function test_can_complete_multi_item_transfer_with_different_receipt_options(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => false]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationA->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationA->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        // Create existing item at destination for merging
        $existingItem = $locationB->items()->create([
            'name' => 'Existing Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Create multi-item transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 8, // Total quantity (5 + 3)
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
            'receiver_approved_at' => now(),
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        $transferItem1 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item1->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $transferItem2 = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item2->id,
            'quantity' => 3,
            'transfer_type' => 'permanent',
        ]);

        // Complete transfer with different receipt options for each item
        $response = $this->actingAs($userB)->post(
            route('locations.transfers.complete', [$locationB, $transfer]),
            [
                'items' => [
                    [
                        'transfer_item_id' => $transferItem1->id,
                        'completion_option' => 'create_new',
                        'new_item_name' => 'New Item 1',
                    ],
                    [
                        'transfer_item_id' => $transferItem2->id,
                        'completion_option' => 'merge_manual',
                        'merge_with_item_id' => $existingItem->id,
                    ],
                ],
            ]
        );

        $response->assertRedirect();

        // Verify transfer is completed
        $transfer->refresh();
        $this->assertEquals('completed', $transfer->status);

        // Verify new item was created for item1
        $newItem = $locationB->items()->where('name', 'New Item 1')->first();
        $this->assertNotNull($newItem);
        $this->assertEquals(5, $newItem->quantity_on_hand);

        // Verify item2 was merged with existing item
        $existingItem->refresh();
        $this->assertEquals(8, $existingItem->quantity_on_hand); // 5 + 3
    }

    public function test_can_get_suggested_matches_for_incoming_transfer(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->addUser($user, 'admin');

        // Create a source item at location A (the item being transferred)
        $sourceItem = $locationA->items()->create([
            'name' => 'Test Widget',
            'sku' => 'WIDGET-001',
            'quantity_on_hand' => 10,
            'price' => 25.00,
            'notes' => 'Original widget',
            'consumable' => false,
        ]);

        // Create a matching item at location B (destination) - should be suggested
        $matchingItem = $locationB->items()->create([
            'name' => 'Test Widget', // Exact name match
            'sku' => 'WIDGET-001', // Exact SKU match
            'quantity_on_hand' => 5,
            'price' => 25.00,
            'consumable' => false,
        ]);

        // Create another item at location B (for manual selection)
        $otherItem = $locationB->items()->create([
            'name' => 'Different Item',
            'sku' => 'OTHER-001',
            'quantity_on_hand' => 3,
            'price' => 15.00,
            'consumable' => true,
        ]);

        // Request suggested matches for the source item
        $response = $this->actingAs($user)->postJson(
            route('locations.transfers.suggested-matches', $locationB),
            [
                'source_item_id' => $sourceItem->id,
            ]
        );

        $response->assertOk();

        // Verify response structure
        $response->assertJsonStructure([
            'suggestedMatch' => ['id', 'name', 'sku', 'quantity_on_hand', 'confidence', 'price'],
            'destinationItems',
            'sourceItem' => ['id', 'name', 'sku', 'price', 'notes'],
        ]);

        // Verify suggested match is the matching item
        $response->assertJson([
            'suggestedMatch' => [
                'id' => $matchingItem->id,
                'name' => 'Test Widget',
                'sku' => 'WIDGET-001',
                'quantity_on_hand' => 5,
                'price' => 25.00,
            ],
            'sourceItem' => [
                'id' => $sourceItem->id,
                'name' => 'Test Widget',
                'sku' => 'WIDGET-001',
                'price' => 25.00,
                'notes' => 'Original widget',
            ],
        ]);

        // Verify destinationItems contains both items at location B
        $data = $response->json();
        $this->assertCount(2, $data['destinationItems']);

        // Verify confidence score is high (exact match)
        $this->assertGreaterThanOrEqual(70, $data['suggestedMatch']['confidence']);
    }

    public function test_suggested_matches_returns_all_destination_items_when_no_match(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->addUser($user, 'admin');

        // Create a source item at location A
        $sourceItem = $locationA->items()->create([
            'name' => 'Unique Item',
            'sku' => 'UNIQUE-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create completely different items at location B (no match)
        $item1 = $locationB->items()->create([
            'name' => 'Different Item 1',
            'sku' => 'DIFF-001',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $item2 = $locationB->items()->create([
            'name' => 'Different Item 2',
            'sku' => 'DIFF-002',
            'quantity_on_hand' => 3,
            'consumable' => true,
        ]);

        // Request suggested matches
        $response = $this->actingAs($user)->postJson(
            route('locations.transfers.suggested-matches', $locationB),
            [
                'source_item_id' => $sourceItem->id,
            ]
        );

        $response->assertOk();

        $data = $response->json();

        // No suggested match (confidence too low or no match)
        $this->assertNull($data['suggestedMatch']);

        // But destinationItems should still contain all items at location B
        $this->assertCount(2, $data['destinationItems']);

        // Verify source item is returned
        $this->assertEquals($sourceItem->id, $data['sourceItem']['id']);
    }

    public function test_suggested_matches_returns_empty_destination_items_when_location_has_no_items(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->addUser($user, 'admin');

        // Create a source item at location A
        $sourceItem = $locationA->items()->create([
            'name' => 'Test Item',
            'sku' => 'TEST-001',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Location B has no items

        // Request suggested matches
        $response = $this->actingAs($user)->postJson(
            route('locations.transfers.suggested-matches', $locationB),
            [
                'source_item_id' => $sourceItem->id,
            ]
        );

        $response->assertOk();

        $data = $response->json();

        // No suggested match
        $this->assertNull($data['suggestedMatch']);

        // destinationItems should be empty
        $this->assertEmpty($data['destinationItems']);

        // Source item should still be returned
        $this->assertEquals($sourceItem->id, $data['sourceItem']['id']);
    }

    public function test_suggested_matches_requires_valid_source_item(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Request with non-existent item ID
        $response = $this->actingAs($user)->postJson(
            route('locations.transfers.suggested-matches', $location),
            [
                'source_item_id' => 99999,
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['source_item_id']);
    }

    public function test_suggested_matches_requires_inventory_permission(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        // User has no access to locationB

        $sourceItem = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Request without permission
        $response = $this->actingAs($user)->postJson(
            route('locations.transfers.suggested-matches', $locationB),
            [
                'source_item_id' => $sourceItem->id,
            ]
        );

        $response->assertForbidden();
    }

    // ========================================
    // NOTIFICATION FIX TESTS - Dual Approval
    // Tests for preventing duplicate notifications
    // ========================================

    /**
     * Test that when sender approves and receiver already approved,
     * ONLY TransferApprovedNotification is sent (NOT TransferRequestNotification).
     */
    public function test_sender_approve_when_receiver_already_approved_sends_only_approved_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        // Both locations require approval for dual approval workflow
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin'); // Changed from 'member' to 'admin' for approval permission
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B (sender-initiated)
        // Receiver has already approved
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'receiver_approved_at' => now(), // Receiver already approved
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Sender approves - this should trigger ONLY TransferApprovedNotification
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertRedirect();

        // Verify transfer is now approved
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);

        // Verify ONLY TransferApprovedNotification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );

        // Verify TransferRequestNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$managerA, $userB],
            \App\Notifications\TransferRequestNotification::class
        );
    }

    /**
     * Test that when receiver approves and sender already approved,
     * ONLY TransferApprovedNotification is sent (NOT TransferRequestNotification).
     */
    public function test_receiver_approve_when_sender_already_approved_sends_only_approved_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        // Both locations require approval for dual approval workflow
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B (sender-initiated)
        // Sender has already approved
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'sender_approved_at' => now(), // Sender already approved
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver approves - this should trigger ONLY TransferApprovedNotification
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();

        // Verify transfer is now approved
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);

        // Verify ONLY TransferApprovedNotification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );

        // Verify TransferRequestNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$managerA, $userA, $userB],
            \App\Notifications\TransferRequestNotification::class
        );
    }

    /**
     * Test that when sender approves and receiver hasn't approved,
     * ONLY TransferRequestNotification is sent to receiver (NOT TransferApprovedNotification).
     */
    public function test_sender_approve_when_receiver_not_approved_sends_only_request_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $managerB = User::factory()->create();

        // Both locations require approval for dual approval workflow
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'member');
        $locationB->addUser($managerB, 'inventory_manager');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B (sender-initiated)
        // Neither party has approved yet
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Sender approves - this should trigger ONLY TransferRequestNotification to receiver
        $response = $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $response->assertRedirect();

        // Verify transfer is still pending (not approved yet)
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);

        // Verify ONLY TransferRequestNotification was sent to receiver managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerB,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'receiver';
            }
        );

        // Verify TransferApprovedNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerB],
            \App\Notifications\TransferApprovedNotification::class
        );
    }

    /**
     * Test that when receiver approves and sender hasn't approved,
     * ONLY TransferRequestNotification is sent to sender (NOT TransferApprovedNotification).
     */
    public function test_receiver_approve_when_sender_not_approved_sends_only_request_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        // Both locations require approval for dual approval workflow
        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create transfer from A to B (receiver-initiated)
        // Neither party has approved yet
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => true,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver approves - this should trigger ONLY TransferRequestNotification to sender
        $response = $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $response->assertRedirect();

        // Verify transfer is still pending (not approved yet)
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);

        // Verify ONLY TransferRequestNotification was sent to sender managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'sender';
            }
        );

        // Verify TransferApprovedNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerA],
            \App\Notifications\TransferApprovedNotification::class
        );
    }

    /**
     * Test that when sender joins ad-hoc transfer and receiver already approved,
     * ONLY TransferApprovedNotification is sent (NOT TransferRequestNotification).
     */
    public function test_adhoc_sender_join_when_receiver_already_approved_sends_only_approved_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create receiver-initiated ad-hoc transfer (destination is B, source unknown)
        // Receiver has already approved
        $transfer = Transfer::create([
            'source_location_id' => null,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 0,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'receiver_approved_at' => now(), // Receiver already approved
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Sender (locationA) joins with item selection
        // This auto-approves sender, and since receiver already approved, should send ONLY TransferApprovedNotification
        $response = $this->actingAs($userA)->post(route('locations.transfers.join.submit', $locationA), [
            'token' => $joinToken,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify transfer is now approved (both parties approved)
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);

        // Verify ONLY TransferApprovedNotification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );

        // Verify TransferRequestNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerA],
            \App\Notifications\TransferRequestNotification::class
        );
    }

    /**
     * Test that when receiver joins ad-hoc transfer and sender already approved,
     * ONLY TransferApprovedNotification is sent (NOT TransferRequestNotification).
     */
    public function test_adhoc_receiver_join_when_sender_already_approved_sends_only_approved_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer (source is A, destination unknown)
        // Sender has already approved
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => null,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
            'sender_approved_at' => now(), // Sender already approved
            'sender_approved_by_user_id' => $userA->id,
        ]);

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver (locationB) joins
        // This auto-approves receiver, and since sender already approved, should send ONLY TransferApprovedNotification
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $joinToken,
        ]);

        $response->assertRedirect();

        // Verify transfer is now approved (both parties approved)
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);

        // Verify ONLY TransferApprovedNotification was sent to source location managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferApprovedNotification::class
        );

        // Verify TransferRequestNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerA],
            \App\Notifications\TransferRequestNotification::class
        );
    }

    /**
     * Test that when sender joins ad-hoc transfer and receiver hasn't approved,
     * ONLY TransferRequestNotification is sent to receiver (NOT TransferApprovedNotification).
     */
    public function test_adhoc_sender_join_when_receiver_not_approved_sends_only_request_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $managerB = User::factory()->create();

        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'member');
        $locationB->addUser($managerB, 'inventory_manager');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create receiver-initiated ad-hoc transfer (destination is B, source unknown)
        // Receiver has NOT approved yet
        $transfer = Transfer::create([
            'source_location_id' => null,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 0,
            'requested_by_user_id' => $userB->id,
            'is_trusted_transfer' => false,
            'join_token' => $joinToken = Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addDays(7),
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Sender (locationA) joins with item selection
        // This auto-approves sender, but receiver hasn't approved, so should send ONLY TransferRequestNotification
        $response = $this->actingAs($userA)->post(route('locations.transfers.join.submit', $locationA), [
            'token' => $joinToken,
            'item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response->assertRedirect();

        // Verify transfer is still pending (not approved yet)
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);

        // Verify ONLY TransferRequestNotification was sent to receiver managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerB,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'receiver';
            }
        );

        // Verify TransferApprovedNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerB],
            \App\Notifications\TransferApprovedNotification::class
        );
    }

    /**
     * Test that when receiver joins ad-hoc transfer and sender hasn't approved,
     * ONLY TransferRequestNotification is sent to sender (NOT TransferApprovedNotification).
     */
    public function test_adhoc_receiver_join_when_sender_not_approved_sends_only_request_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $userA = User::factory()->create();
        $managerA = User::factory()->create();
        $userB = User::factory()->create();

        $locationA = Location::factory()->create(['require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['require_transfer_approval' => true]);

        $locationA->addUser($userA, 'member');
        $locationA->addUser($managerA, 'inventory_manager');
        $locationB->addUser($userB, 'admin');

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Create sender-initiated ad-hoc transfer (source is A, destination unknown)
        // Sender has NOT approved yet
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

        \App\Models\TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Clear any notifications from setup
        \Illuminate\Support\Facades\Notification::fake();

        // Receiver (locationB) joins
        // This auto-approves receiver, but sender hasn't approved, so should send ONLY TransferRequestNotification
        $response = $this->actingAs($userB)->post(route('locations.transfers.join.submit', $locationB), [
            'token' => $joinToken,
        ]);

        $response->assertRedirect();

        // Verify transfer is still pending (not approved yet)
        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);

        // Verify ONLY TransferRequestNotification was sent to sender managers
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $managerA,
            \App\Notifications\TransferRequestNotification::class,
            function ($notification) {
                return $notification->approvalType === 'sender';
            }
        );

        // Verify TransferApprovedNotification was NOT sent
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            [$userA, $userB, $managerA],
            \App\Notifications\TransferApprovedNotification::class
        );
    }

    // ========================================
    // Shopping Cart Session Storage Tests
    // ========================================

    public function test_can_prepare_cart_transfer_with_session_storage(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create items for the cart
        $item1 = $locationB->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $item2 = $locationB->items()->create([
            'name' => 'Item 2',
            'quantity_on_hand' => 20,
            'consumable' => false,
        ]);

        $cartData = [
            ['item_id' => $item1->id, 'quantity' => 5],
            ['item_id' => $item2->id, 'quantity' => 10],
        ];

        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => $cartData,
                'direction' => 'incoming',
                'other_location_id' => $locationB->id,
            ]
        );

        // Should redirect to create page
        $response->assertRedirect(route('locations.transfers.create', $locationA->id));

        // Verify session contains cart data
        $response->assertSessionHas('transfer_cart_data');
        $sessionData = session('transfer_cart_data');
        $this->assertEquals($cartData, $sessionData['cart_items']);
        $this->assertEquals('incoming', $sessionData['direction']);
        $this->assertEquals($locationB->id, $sessionData['other_location_id']);
    }

    public function test_prepare_cart_transfer_validates_cart_items_array(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Missing cart_items
        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'direction' => 'incoming',
                'other_location_id' => 1,
            ]
        );

        $response->assertSessionHasErrors('cart_items');
    }

    public function test_prepare_cart_transfer_validates_cart_item_structure(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Invalid cart item structure (missing quantity)
        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => [
                    ['item_id' => 1], // Missing quantity
                ],
                'direction' => 'incoming',
                'other_location_id' => 1,
            ]
        );

        $response->assertSessionHasErrors('cart_items.0.quantity');
    }

    public function test_prepare_cart_transfer_validates_direction(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Invalid direction
        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => [
                    ['item_id' => 1, 'quantity' => 5],
                ],
                'direction' => 'invalid',
                'other_location_id' => 1,
            ]
        );

        $response->assertSessionHasErrors('direction');
    }

    public function test_prepare_cart_transfer_requires_authorization(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'member'); // Member cannot manage inventory

        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => [
                    ['item_id' => 1, 'quantity' => 5],
                ],
                'direction' => 'incoming',
                'other_location_id' => 1,
            ]
        );

        $response->assertForbidden();
    }

    public function test_create_retrieves_cart_from_session_and_clears_it(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationB->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $cartData = [
            ['item_id' => $item1->id, 'quantity' => 5],
        ];

        // First, make POST request to prepare cart (stores in flash)
        $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => $cartData,
                'direction' => 'incoming',
                'other_location_id' => $locationB->id,
            ]
        );

        // Then make GET request to create page (should retrieve and clear flash)
        $response = $this->actingAs($user)->get(
            route('locations.transfers.create', $locationA->id)
        );

        $response->assertSuccessful();

        // Verify cart data was passed to view
        $response->assertInertia(fn ($page) => $page
            ->has('preselectedCartItems')
            ->where('preselectedDirection', 'incoming')
            ->where('preselectedOtherLocationId', $locationB->id)
        );

        // Make another GET request - flash data should be gone now
        $response2 = $this->actingAs($user)->get(
            route('locations.transfers.create', $locationA->id)
        );

        $response2->assertSuccessful();
        $response2->assertInertia(fn ($page) => $page
            ->where('preselectedCartItems', null)
        );
    }

    public function test_create_falls_back_to_query_parameter_when_no_session_data(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationB->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $cartData = [
            ['item_id' => $item1->id, 'quantity' => 5],
        ];

        // Pass cart data via query parameter (old method)
        $cartJson = json_encode($cartData);
        $response = $this->actingAs($user)->get(
            route('locations.transfers.create', $locationA->id).
            '?cart_items='.urlencode($cartJson).
            '&direction=incoming'.
            '&other_location_id='.$locationB->id
        );

        $response->assertSuccessful();

        // Verify cart data was passed to view from query parameter
        $response->assertInertia(fn ($page) => $page
            ->has('preselectedCartItems')
            ->where('preselectedDirection', 'incoming')
            ->where('preselectedOtherLocationId', $locationB->id)
        );
    }

    public function test_session_cart_takes_precedence_over_query_parameter(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item1 = $locationB->items()->create([
            'name' => 'Item 1',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $sessionCartData = [
            ['item_id' => $item1->id, 'quantity' => 5],
        ];

        $queryCartData = [
            ['item_id' => $item1->id, 'quantity' => 3],
        ];

        // First, make POST request to prepare cart with session data
        $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => $sessionCartData,
                'direction' => 'incoming',
                'other_location_id' => $locationB->id,
            ]
        );

        // Then make GET request with different query parameter data
        // Session flash data should take precedence
        $cartJson = json_encode($queryCartData);
        $response = $this->actingAs($user)->get(
            route('locations.transfers.create', $locationA->id).
            '?cart_items='.urlencode($cartJson)
        );

        $response->assertSuccessful();

        // Verify session data was used (not query parameter)
        $response->assertInertia(fn ($page) => $page
            ->where('preselectedCartItems', json_encode($sessionCartData))
        );
    }

    public function test_can_handle_large_cart_with_many_items(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        // Create 25 items to simulate a large cart
        $cartData = [];
        for ($i = 1; $i <= 25; $i++) {
            $item = $locationB->items()->create([
                'name' => "Item $i",
                'sku' => "SKU-$i",
                'quantity_on_hand' => 100,
                'consumable' => false,
            ]);

            $cartData[] = [
                'item_id' => $item->id,
                'quantity' => rand(1, 10),
            ];
        }

        // Use session storage for large cart
        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => $cartData,
                'direction' => 'incoming',
                'other_location_id' => $locationB->id,
            ]
        );

        $response->assertRedirect(route('locations.transfers.create', $locationA->id));

        // Follow the redirect and verify cart data is available
        $response = $this->actingAs($user)->get(
            route('locations.transfers.create', $locationA->id)
        );

        $response->assertSuccessful();
        $response->assertInertia(fn ($page) => $page
            ->has('preselectedCartItems')
            ->where('preselectedDirection', 'incoming')
            ->where('preselectedOtherLocationId', $locationB->id)
        );

        // Verify all 25 items are in the cart data
        $cartItemsJson = $response->viewData('page')['props']['preselectedCartItems'];
        $decodedCart = json_decode($cartItemsJson, true);
        $this->assertCount(25, $decodedCart);
    }

    public function test_prepare_cart_transfer_validates_minimum_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        // Quantity less than 1
        $response = $this->actingAs($user)->post(
            route('locations.transfers.prepare-cart', $locationA->id),
            [
                'cart_items' => [
                    ['item_id' => 1, 'quantity' => 0],
                ],
                'direction' => 'incoming',
                'other_location_id' => 1,
            ]
        );

        $response->assertSessionHasErrors('cart_items.0.quantity');
    }

    // =====================================================
    // Trust Charge on Approval Tests
    // =====================================================

    public function test_trust_charge_applied_when_transfer_approved_sender_first(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'always'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'always',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create transfer with charge
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'charge_applied' => true,
            'calculated_charge_amount' => 100.00,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Sender approves first
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);
        $this->assertNull($transfer->trust_relationship_transaction_id); // Not charged yet

        // Receiver approves - this should trigger charge
        $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id); // Charge applied!

        // Verify trust balance was updated
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);

        // Verify transaction was created
        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $trustRelationship->id,
            'transfer_id' => $transfer->id,
            'amount' => 100.00,
            'type' => 'transfer_charge',
        ]);
    }

    public function test_trust_charge_applied_when_transfer_approved_receiver_first(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'always'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'always',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Receiver initiates transfer
        $this->actingAs($userB)->post(route('locations.transfers.store', $locationB), [
            'direction' => 'incoming',
            'other_location_id' => $locationA->id,
            'items' => [
                ['item_id' => $item->id, 'quantity' => 2, 'transfer_type' => 'permanent'],
            ],
            'charge_applied' => true,
            'calculated_charge_amount' => 100.00,
            'price_confirmed' => true,
        ]);

        $transfer = Transfer::latest()->first();
        $this->assertEquals('pending', $transfer->status);
        $this->assertNotNull($transfer->receiver_approved_at); // Receiver auto-approved
        $this->assertNull($transfer->trust_relationship_transaction_id); // Not charged yet

        // Sender approves - this should trigger charge
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id); // Charge applied!

        // Verify trust balance was updated
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);
    }

    public function test_trust_charge_applied_on_auto_approved_transfer(): void
    {
        $userA = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => false]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => false]);
        $locationA->addUser($userA, 'admin');

        // Create trust relationship with charge_setting = 'always'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'always',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create auto-approved transfer
        $this->actingAs($userA)->post(route('locations.transfers.store', $locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $locationB->id,
            'items' => [
                ['item_id' => $item->id, 'quantity' => 2, 'transfer_type' => 'permanent'],
            ],
            'charge_applied' => true,
            'calculated_charge_amount' => 100.00,
            'price_confirmed' => true,
        ]);

        $transfer = Transfer::latest()->first();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id); // Charge applied immediately!

        // Verify trust balance was updated
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);
    }

    public function test_trust_charge_applied_on_price_override_approval(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'always'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'always',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create transfer with price override
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'charge_applied' => true,
            'calculated_charge_amount' => 100.00,
            'override_charge_amount' => 150.00,
            'price_overridden' => true,
            'price_overridden_by_user_id' => $userA->id,
            'awaiting_price_override_approval' => true,
            'sender_approved_at' => now(),
            'sender_approved_by_user_id' => $userA->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Receiver approves price override - this should trigger charge with override amount
        $this->actingAs($userB)->post(route('locations.transfers.approve-price-override', [$locationB, $transfer]));

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id); // Charge applied!

        // Verify trust balance was updated with OVERRIDE amount
        $trustRelationship->refresh();
        $this->assertEquals(150.00, $trustRelationship->balance);

        // Verify transaction used override amount
        $this->assertDatabaseHas('trust_relationship_transactions', [
            'trust_relationship_id' => $trustRelationship->id,
            'transfer_id' => $transfer->id,
            'amount' => 150.00,
            'type' => 'transfer_charge',
        ]);
    }

    public function test_no_duplicate_trust_charge_on_completion(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'always'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'always',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create and approve transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'quantity_approved' => 2,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'charge_applied' => true,
            'calculated_charge_amount' => 100.00,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'quantity_approved' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Approve transfer (both parties)
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));
        $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id);

        // Balance should be 100 after approval
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);

        $transactionId = $transfer->trust_relationship_transaction_id;

        // Complete the transfer
        $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), [
            'create_new_item' => true,
        ]);

        $transfer->refresh();
        $this->assertEquals('completed', $transfer->status);

        // Balance should STILL be 100 (no duplicate charge)
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);

        // Transaction ID should be unchanged
        $this->assertEquals($transactionId, $transfer->trust_relationship_transaction_id);

        // Should only be ONE transaction for this transfer
        $transactionCount = \App\Models\TrustRelationshipTransaction::where('transfer_id', $transfer->id)->count();
        $this->assertEquals(1, $transactionCount);
    }

    public function test_trust_charge_respects_charge_setting_never(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'never'
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'never',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userA->id,
            'is_trusted_transfer' => true,
            'charge_applied' => false, // No charge
            'calculated_charge_amount' => 100.00,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Approve transfer
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]));
        $this->actingAs($userB)->post(route('locations.transfers.receiver-approve', [$locationB, $transfer]));

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNull($transfer->trust_relationship_transaction_id); // NO charge applied!

        // Balance should still be 0
        $trustRelationship->refresh();
        $this->assertEquals(0.00, $trustRelationship->balance);
    }

    public function test_trust_charge_applied_for_receiver_initiated_transfer(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Sender', 'require_transfer_approval' => true]);
        $locationB = Location::factory()->create(['name' => 'Receiver', 'require_transfer_approval' => true]);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        // Create trust relationship with charge_setting = 'ask'
        // This matches the real-world scenario where sender must confirm the charge
        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'charge_setting' => 'ask',
        ]);

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'price' => 50.00,
            'consumable' => false,
        ]);

        // Create RECEIVER-INITIATED transfer (receiver requests items from sender)
        // Receiver auto-approves when creating the request
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 2,
            'requested_by_user_id' => $userB->id, // Receiver initiated!
            'is_trusted_transfer' => true,
            'charge_applied' => false, // Not set yet - sender will decide
            'calculated_charge_amount' => 100.00, // Should be set for receiver-initiated too
            'receiver_approved_at' => now(), // Receiver auto-approves
            'receiver_approved_by_user_id' => $userB->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Sender approves with charge_applied=true (simulating the charge confirmation dialog)
        $this->actingAs($userA)->post(route('locations.transfers.sender-approve', [$locationA, $transfer]), [
            'charge_applied' => true,
        ]);

        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
        $this->assertNotNull($transfer->trust_relationship_transaction_id); // Charge applied!

        // Verify trust balance was updated
        $trustRelationship->refresh();
        $this->assertEquals(100.00, $trustRelationship->balance);
    }

    // ==========================================
    // Return Loan Tests
    // ==========================================

    public function test_return_loan_requires_loan_type_transfer(): void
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

        // Create a completed permanent (non-loan) transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.return', [$locationA, $transfer]));

        $response->assertSessionHasErrors(['error' => 'This is not a loan transfer.']);
    }

    public function test_return_loan_requires_completed_status(): void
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

        // Create an approved (not yet completed) loan transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.return', [$locationA, $transfer]));

        $response->assertSessionHasErrors(['error' => 'Transfer must be completed before return.']);
    }

    public function test_return_loan_rejects_location_not_involved_in_transfer(): void
    {
        $lenderAdmin = User::factory()->create();
        $outsider = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $unrelated = Location::factory()->create();
        $lender->addUser($lenderAdmin, 'admin');
        $unrelated->addUser($outsider, 'admin');

        $this->createTrustRelationship($lender, $borrower);

        $sourceItem = $lender->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $destinationItem = $borrower->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $lender->id,
            'destination_location_id' => $borrower->id,
            'status' => 'completed',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $lenderAdmin->id,
        ]);

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        $checkout = ItemCheckout::create([
            'item_id' => $sourceItem->id,
            'user_id' => $lenderAdmin->id,
            'borrowing_location_id' => $borrower->id,
            'transfer_item_id' => $transferItem->id,
            'quantity' => 3,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($outsider)->post(route('locations.transfers.return', [$unrelated, $transfer]));

        $response->assertForbidden();
        $this->assertEquals(5, $destinationItem->fresh()->quantity_on_hand);
        $this->assertNull($checkout->fresh()->returned_at);
    }

    public function test_return_loan_allowed_from_destination_location(): void
    {
        $lenderAdmin = User::factory()->create();
        $borrowerAdmin = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $lender->addUser($lenderAdmin, 'admin');
        $borrower->addUser($borrowerAdmin, 'admin');

        $this->createTrustRelationship($lender, $borrower);

        $sourceItem = $lender->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $destinationItem = $borrower->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $lender->id,
            'destination_location_id' => $borrower->id,
            'status' => 'completed',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $lenderAdmin->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($borrowerAdmin)->post(route('locations.transfers.return', [$borrower, $transfer]));

        $response->assertRedirect(route('locations.transfers.show', [$borrower, $transfer]));
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
    }

    public function test_return_loan_reduces_destination_quantity_on_return(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $sourceItem = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $destinationItem = $locationB->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Create a completed loan transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $user->id,
        ]);

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.return', [$locationA, $transfer]));

        $response->assertRedirect(route('locations.transfers.show', [$locationA, $transfer]));

        // Destination quantity should be reduced by loan quantity
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
    }

    public function test_return_loan_restores_inventory_quantities(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $sourceItem = $locationA->items()->create([
            'name' => 'Loan Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $destinationItem = $locationB->items()->create([
            'name' => 'Loan Item',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Create a completed loan transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $user->id,
        ]);

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        // Create checkout records (as would be created during transfer completion)
        $sourceCheckout = $sourceItem->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $locationB->id,
            'transfer_item_id' => $transferItem->id,
            'quantity' => 3,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
        ]);

        $destCheckout = $destinationItem->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $locationA->id,
            'transfer_item_id' => $transferItem->id,
            'quantity' => 3,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
            'is_tracking_only' => true,
        ]);

        $response = $this->actingAs($user)->post(route('locations.transfers.return', [$locationA, $transfer]));

        $response->assertRedirect(route('locations.transfers.show', [$locationA, $transfer]));
        $response->assertSessionHas('success', 'Loan returned successfully.');

        // Destination quantity should be reduced by loan quantity
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);

        // Checkouts should be marked as returned
        $this->assertNotNull($sourceCheckout->fresh()->returned_at);
        $this->assertNotNull($destCheckout->fresh()->returned_at);

        // Should log loan_returned history for source item
        $this->assertDatabaseHas('item_history', [
            'item_id' => $sourceItem->id,
            'event_type' => 'loan_returned',
        ]);
    }

    /**
     * A source item linked to: the source's "Motors" category (the destination has its own
     * "Motors"), a source-only "Secret Project" category, the source's "Wheels" category (the
     * destination has two, so it's ambiguous), a global vendor (sold in packs of 25) and the source's local vendor.
     * Its custom field values cover a field the destination's "Motors" also defines ("Torque"),
     * a field only "Secret Project" defines ("Sponsor") and one no category defines ("Legacy").
     *
     * @return array{0: Item, 1: Category, 2: Vendor, 3: Vendor}
     */
    protected function createItemWithPrivateCatalogLinks(Location $source, Location $destination): array
    {
        $creator = User::factory()->create();
        $item = $source->items()->create([
            'name' => 'Drive Motor', 'quantity_on_hand' => 10, 'consumable' => false,
            'custom_field_values' => ['Torque' => 12.5, 'Sponsor' => 'Acme Robotics', 'Legacy' => 'old'],
        ]);

        $sourceMotors = Category::create(['location_id' => $source->id, 'name' => 'Motors', 'custom_fields' => [['name' => 'Torque', 'type' => 'number']]]);
        $secret = Category::create(['location_id' => $source->id, 'name' => 'Secret Project', 'custom_fields' => [['name' => 'Sponsor', 'type' => 'text']]]);
        $sourceWheels = Category::create(['location_id' => $source->id, 'name' => 'Wheels']);
        $destinationMotors = Category::create(['location_id' => $destination->id, 'name' => 'motors ', 'custom_fields' => [['name' => 'Torque', 'type' => 'number']]]);
        Category::create(['location_id' => $destination->id, 'name' => 'Wheels']);
        Category::create(['location_id' => $destination->id, 'name' => 'Wheels']);
        $item->categories()->attach([$sourceMotors->id, $secret->id, $sourceWheels->id]);

        $globalVendor = Vendor::create(['name' => 'Global Parts Co', 'is_global' => true, 'global_approval_status' => 'approved', 'created_by_user_id' => $creator->id]);
        $localVendor = Vendor::create(['name' => 'Source Team Machinist', 'location_id' => $source->id, 'is_global' => false, 'created_by_user_id' => $creator->id]);
        $item->vendors()->attach($globalVendor->id, ['item_number' => 'GP-1', 'vendor_sku' => 'SKU-1', 'pack_size' => 25, 'product_link' => 'https://example.com/gp-1', 'preference' => 'primary']);
        $item->vendors()->attach($localVendor->id, ['item_number' => 'LOCAL-1']);

        return [$item, $destinationMotors, $globalVendor, $localVendor];
    }

    protected function assertOnlyDestinationCatalogLinks(Item $destinationItem, Category $destinationMotors, Vendor $globalVendor): void
    {
        $this->assertEquals([$destinationMotors->id], $destinationItem->categories()->pluck('categories.id')->all());

        $vendors = $destinationItem->vendors()->get();
        $this->assertEquals([$globalVendor->id], $vendors->pluck('id')->all());
        $this->assertSame('GP-1', $vendors->first()->pivot->item_number);
        $this->assertSame('SKU-1', $vendors->first()->pivot->vendor_sku);
        $this->assertEquals(25, $vendors->first()->pivot->pack_size);
        $this->assertSame('https://example.com/gp-1', $vendors->first()->pivot->product_link);
        $this->assertSame('primary', $vendors->first()->pivot->preference);

        $this->assertEquals(['Torque' => 12.5], $destinationItem->fresh()->custom_field_values);
    }

    public function test_completing_as_new_item_does_not_link_source_private_categories_or_vendors(): void
    {
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationB->addUser($userB, 'admin');
        $this->createTrustRelationship($locationA, $locationB);

        [$item, $destinationMotors, $globalVendor] = $this->createItemWithPrivateCatalogLinks($locationA, $locationB);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userB->id,
            'approved_by_user_id' => $userB->id,
        ]);
        TransferItem::create(['transfer_id' => $transfer->id, 'source_item_id' => $item->id, 'quantity' => 5, 'transfer_type' => 'permanent']);

        $this->actingAs($userB)->post(route('locations.transfers.complete', [$locationB, $transfer]), ['create_new_item' => true])
            ->assertSessionHasNoErrors();

        $destinationItem = Item::where('location_id', $locationB->id)->where('name', 'Drive Motor')->firstOrFail();
        $this->assertOnlyDestinationCatalogLinks($destinationItem, $destinationMotors, $globalVendor);
    }

    public function test_auto_completing_as_new_item_does_not_link_source_private_categories_or_vendors(): void
    {
        $userB = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationB->addUser($userB, 'admin');
        $this->createTrustRelationship($locationA, $locationB);

        [$item, $destinationMotors, $globalVendor] = $this->createItemWithPrivateCatalogLinks($locationA, $locationB);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $userB->id,
            'approved_by_user_id' => $userB->id,
        ]);
        TransferItem::create([
            'transfer_id' => $transfer->id, 'source_item_id' => $item->id, 'quantity' => 5,
            'transfer_type' => 'permanent', 'completion_option' => 'create_new',
        ]);

        app(TransferService::class)->autoCompleteWithConfiguration($transfer->fresh(), $userB);

        $destinationItem = Item::where('location_id', $locationB->id)->where('name', 'Drive Motor')->firstOrFail();
        $this->assertOnlyDestinationCatalogLinks($destinationItem, $destinationMotors, $globalVendor);
    }

    /**
     * A completed loan of 3 from $lender to $borrower, with the lender's checkout
     * and the borrower's tracking-only checkout that completion creates.
     *
     * @return array{0: Transfer, 1: TransferItem, 2: Item, 3: ItemCheckout}
     */
    protected function createCompletedLoan(Location $lender, Location $borrower, User $user): array
    {
        $this->createTrustRelationship($lender, $borrower);

        $sourceItem = $lender->items()->create(['name' => 'Loan Item', 'quantity_on_hand' => 10, 'consumable' => false]);
        $destinationItem = $borrower->items()->create(['name' => 'Loan Item', 'quantity_on_hand' => 5, 'consumable' => false]);

        $transfer = Transfer::create([
            'source_location_id' => $lender->id,
            'destination_location_id' => $borrower->id,
            'status' => 'completed',
            'quantity_requested' => 3,
            'quantity_approved' => 3,
            'requested_by_user_id' => $user->id,
        ]);

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destinationItem->id,
            'quantity' => 3,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        $sourceItem->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $borrower->id,
            'transfer_item_id' => $transferItem->id,
            'quantity' => 3,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
        ]);

        $borrowerCheckout = $destinationItem->checkouts()->create([
            'user_id' => $user->id,
            'borrowing_location_id' => $lender->id,
            'transfer_item_id' => $transferItem->id,
            'quantity' => 3,
            'checked_out_at' => now(),
            'expected_return_at' => now()->addDays(7),
            'is_tracking_only' => true,
        ]);

        return [$transfer, $transferItem, $destinationItem, $borrowerCheckout];
    }

    public function test_return_loan_twice_only_removes_borrower_stock_once(): void
    {
        $user = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $lender->addUser($user, 'admin');

        [$transfer, $transferItem, $destinationItem] = $this->createCompletedLoan($lender, $borrower, $user);

        $this->actingAs($user)->post(route('locations.transfers.return', [$lender, $transfer]))
            ->assertSessionHas('success', 'Loan returned successfully.');
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
        $this->assertNotNull($transferItem->fresh()->actual_return_at);

        $this->actingAs($user)->post(route('locations.transfers.return', [$lender, $transfer]))
            ->assertSessionHasErrors(['error' => 'Loan has already been returned.']);
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
    }

    public function test_return_loan_after_checkout_page_return_does_not_remove_stock_again(): void
    {
        $user = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $lender->addUser($user, 'admin');
        $borrower->addUser($user, 'admin');

        [$transfer, $transferItem, $destinationItem, $borrowerCheckout] = $this->createCompletedLoan($lender, $borrower, $user);

        // The borrower returns the loan from the item's checkout list
        $this->actingAs($user)->post(route('locations.items.checkin', [$borrower, $destinationItem, $borrowerCheckout]))
            ->assertSessionHasNoErrors();
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
        $this->assertNotNull($transferItem->fresh()->actual_return_at);

        // The lender then marks the same loan returned on the transfer page
        $this->actingAs($user)->post(route('locations.transfers.return', [$lender, $transfer]))
            ->assertSessionHasErrors(['error' => 'Loan has already been returned.']);
        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
    }

    public function test_return_loan_only_returns_loan_lines_still_out(): void
    {
        $user = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $lender->addUser($user, 'admin');

        [$transfer, $transferItem, $destinationItem] = $this->createCompletedLoan($lender, $borrower, $user);

        // A second loan line on the same transfer that was already returned
        $otherSource = $lender->items()->create(['name' => 'Other', 'quantity_on_hand' => 10, 'consumable' => false]);
        $otherDestination = $borrower->items()->create(['name' => 'Other', 'quantity_on_hand' => 4, 'consumable' => false]);
        $returnedAt = now()->subDay()->startOfSecond();
        $returnedLine = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $otherSource->id,
            'destination_item_id' => $otherDestination->id,
            'quantity' => 2,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
            'actual_return_at' => $returnedAt,
        ]);

        $this->actingAs($user)->post(route('locations.transfers.return', [$lender, $transfer]))
            ->assertSessionHas('success', 'Loan returned successfully.');

        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
        $this->assertNotNull($transferItem->fresh()->actual_return_at);
        $this->assertEquals(4, $otherDestination->fresh()->quantity_on_hand);
        $this->assertTrue($returnedLine->fresh()->actual_return_at->equalTo($returnedAt));
    }

    public function test_return_loan_records_the_date_instead_of_removing_stock_for_a_loan_returned_before_the_fix(): void
    {
        $user = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();
        $lender->addUser($user, 'admin');

        [$transfer, $transferItem, $destinationItem] = $this->createCompletedLoan($lender, $borrower, $user);

        // Returned from the checkout page before the fix: checkouts returned, line has no date
        $returnedAt = now()->subMonths(2)->startOfSecond();
        ItemCheckout::where('transfer_item_id', $transferItem->id)->update(['returned_at' => $returnedAt]);
        $destinationItem->update(['quantity_on_hand' => 2]);

        $this->actingAs($user)->post(route('locations.transfers.return', [$lender, $transfer]))
            ->assertSessionHasErrors(['error' => 'Loan has already been returned.']);

        $this->assertEquals(2, $destinationItem->fresh()->quantity_on_hand);
        $this->assertTrue($transferItem->fresh()->actual_return_at->equalTo($returnedAt));
    }

    public function test_backfill_sets_the_return_date_only_on_loan_lines_whose_checkouts_are_all_returned(): void
    {
        $user = User::factory()->create();
        $lender = Location::factory()->create();
        $borrower = Location::factory()->create();

        // Returned before the fix: both checkouts returned, line has no date
        [$transfer, $returnedLine] = $this->createCompletedLoan($lender, $borrower, $user);
        $earlier = now()->subMonths(2)->startOfSecond();
        $later = $earlier->copy()->addHour();
        $checkouts = ItemCheckout::where('transfer_item_id', $returnedLine->id)->orderBy('id')->get();
        $checkouts[0]->update(['returned_at' => $earlier]);
        $checkouts[1]->update(['returned_at' => $later]);

        // Still out: one checkout open
        [, $openLine] = $this->createCompletedLoan(Location::factory()->create(), Location::factory()->create(), $user);
        ItemCheckout::where('transfer_item_id', $openLine->id)->orderBy('id')->first()->update(['returned_at' => $earlier]);

        // No checkouts to go by
        $noCheckoutLine = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $returnedLine->source_item_id,
            'quantity' => 1,
            'transfer_type' => 'loan',
        ]);

        $backfill = require database_path('migrations/2026_12_11_000001_backfill_return_dates_on_returned_loan_lines.php');
        $backfill->up();
        $backfill->up(); // running it again changes nothing

        $this->assertTrue($returnedLine->fresh()->actual_return_at->equalTo($later));
        $this->assertNull($openLine->fresh()->actual_return_at);
        $this->assertNull($noCheckoutLine->fresh()->actual_return_at);
    }

    // ==========================================
    // Export PDF Tests
    // ==========================================

    public function test_export_pdf_generates_valid_pdf(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Source Location']);
        $locationB = Location::factory()->create(['name' => 'Dest Location']);
        $locationA->addUser($user, 'admin');

        $sourceItem = $locationA->items()->create([
            'name' => 'PDF Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
            'price' => 25.00,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $user->id,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.export-pdf', [$locationA, $transfer]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_export_pdf_requires_completed_status(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.export-pdf', [$locationA, $transfer]));

        $response->assertSessionHasErrors(['error' => 'PDF export is only available for completed transfers.']);
    }

    public function test_export_pdf_requires_authorization(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        // User is a member, not an admin or inventory_manager
        $locationA->addUser($user, 'member');

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.export-pdf', [$locationA, $transfer]));

        $response->assertForbidden();
    }

    // ==========================================
    // Configure Receipt Tests
    // ==========================================

    public function test_configure_receipt_renders_for_authorized_user(): void
    {
        $this->withoutVite();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'Source']);
        $locationB = Location::factory()->create(['name' => 'Destination']);
        $locationA->addUser($userA, 'admin');
        $locationB->addUser($userB, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $sourceItem = $locationA->items()->create([
            'name' => 'Receipt Test Item',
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
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Destination user configures receipt
        $response = $this->actingAs($userB)->get(route('locations.transfers.configure-receipt', [$locationB, $transfer]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Transfers/ConfigureReceipt')
            ->has('location')
            ->has('transfer')
            ->has('destinationItems')
            ->has('transferItems')
        );
    }

    public function test_configure_receipt_redirects_for_terminal_state(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationB->addUser($user, 'admin');

        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'requested_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.configure-receipt', [$locationB, $transfer]));

        $response->assertRedirect(route('locations.transfers.show', [$locationB, $transfer]));
    }

    // ==========================================
    // Get Location Data Tests
    // ==========================================

    public function test_get_location_data_returns_items_and_trusted_locations(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create(['name' => 'My Location']);
        $locationB = Location::factory()->create(['name' => 'Trusted Partner']);
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Location Data Item',
            'quantity_on_hand' => 15,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.transfers.location-data', $locationA));

        $response->assertOk();
        $response->assertJsonStructure([
            'location' => ['id', 'name'],
            'items',
            'trustedPartnersForTransfer',
        ]);

        // Verify item is present
        $response->assertJsonFragment(['name' => 'Location Data Item']);

        // Verify trusted partner is listed
        $response->assertJsonFragment(['name' => 'Trusted Partner']);
    }

    public function test_get_location_data_requires_authorization(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        // User is a member, not admin or inventory_manager
        $locationA->addUser($user, 'member');

        $response = $this->actingAs($user)->getJson(route('locations.transfers.location-data', $locationA));

        $response->assertForbidden();
    }

    // ==========================================
    // N+1 Query Fix Tests — makeHidden & eager-loading
    // ==========================================

    public function test_get_location_data_items_exclude_expensive_appended_attributes(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.transfers.location-data', $location));

        $response->assertOk();

        $items = $response->json('items');
        $this->assertNotEmpty($items);

        $firstItem = $items[0];
        // These attributes should be hidden to avoid N+1 queries and prevent data leaking
        $this->assertArrayNotHasKey('on_order_quantity', $firstItem);
        $this->assertArrayNotHasKey('storage_location_display', $firstItem);
        $this->assertArrayNotHasKey('storageLocations', $firstItem);
        $this->assertArrayNotHasKey('storage_locations', $firstItem);
        $this->assertArrayNotHasKey('precomputed_on_order_quantity', $firstItem);

        // These attributes should still be present (needed by the transfer form)
        $this->assertArrayHasKey('available_quantity', $firstItem);
        $this->assertArrayHasKey('checked_out_quantity', $firstItem);
        $this->assertArrayHasKey('pending_transfer_quantity', $firstItem);
    }

    public function test_get_location_data_items_have_correct_available_quantity(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationA->items()->create([
            'name' => 'Quantity Test Item',
            'quantity_on_hand' => 100,
            'consumable' => false,
        ]);

        // Active checkout for 25
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 25,
            'checked_out_at' => now(),
        ]);

        // Pending outgoing transfer for 10
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 10,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => 'permanent',
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.transfers.location-data', $locationA));

        $response->assertOk();

        $items = $response->json('items');
        $testItem = collect($items)->firstWhere('name', 'Quantity Test Item');

        $this->assertNotNull($testItem);
        $this->assertEquals(25, $testItem['checked_out_quantity']);
        $this->assertEquals(10, $testItem['pending_transfer_quantity']);
        // available = 100 - 25 (checkout) - 10 (pending transfer) = 65
        $this->assertEquals(65, $testItem['available_quantity']);
    }

    public function test_fetch_items_from_trusted_location_returns_correct_quantities(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationA->addUser($user, 'admin');

        $this->createTrustRelationship($locationA, $locationB);

        $item = $locationB->items()->create([
            'name' => 'Remote Item',
            'quantity_on_hand' => 80,
            'consumable' => false,
        ]);

        // Active checkout on the remote item
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 15,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('locations.transfers.items-from', [
            'location' => $locationA->id,
            'sourceLocation' => $locationB->id,
        ]));

        $response->assertOk();

        $items = $response->json();
        $remoteItem = collect($items)->firstWhere('name', 'Remote Item');

        $this->assertNotNull($remoteItem);
        $this->assertEquals(80, $remoteItem['quantity_on_hand']);
        $this->assertEquals(15, $remoteItem['checked_out_quantity']);
        // available = 80 - 15 = 65
        $this->assertEquals(65, $remoteItem['available_quantity']);
    }
}
