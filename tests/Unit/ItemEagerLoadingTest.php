<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tests for Item model eager-loading optimizations.
 *
 * Covers the new code paths added to fix N+1 queries:
 * - checked_out_quantity accessor using eager-loaded activeCheckouts
 * - on_order_quantity accessor using precomputed values
 * - precomputeOnOrderQuantities() batch method
 * - storage_location_display accessor using eager-loaded storageLocations
 */
class ItemEagerLoadingTest extends TestCase
{
    use RefreshDatabase;

    // ==========================================
    // checked_out_quantity with eager-loaded activeCheckouts
    // ==========================================

    public function test_checked_out_quantity_with_eager_loaded_active_checkouts(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 25,
            'checked_out_at' => now(),
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 10,
            'checked_out_at' => now(),
        ]);

        // Load via eager-loading (the new code path)
        $eagerItem = Item::with('activeCheckouts')->find($item->id);

        $this->assertTrue($eagerItem->relationLoaded('activeCheckouts'));
        $this->assertEquals(35, $eagerItem->checked_out_quantity);
    }

    public function test_checked_out_quantity_eager_loaded_excludes_tracking_only(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Regular checkout — affects quantity
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 20,
            'checked_out_at' => now(),
            'is_tracking_only' => false,
        ]);

        // Tracking-only checkout — should NOT affect quantity
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 15,
            'checked_out_at' => now(),
            'is_tracking_only' => true,
        ]);

        $eagerItem = Item::with('activeCheckouts')->find($item->id);

        $this->assertTrue($eagerItem->relationLoaded('activeCheckouts'));
        // Should only count the non-tracking checkout (20), not the tracking one (15)
        $this->assertEquals(20, $eagerItem->checked_out_quantity);
    }

    public function test_checked_out_quantity_eager_loaded_excludes_returned_checkouts(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Active checkout
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 20,
            'checked_out_at' => now(),
        ]);

        // Returned checkout — should not be in activeCheckouts
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 30,
            'checked_out_at' => now()->subDays(1),
            'returned_at' => now(),
        ]);

        $eagerItem = Item::with('activeCheckouts')->find($item->id);

        // activeCheckouts scope filters returned, so only 20 should count
        $this->assertEquals(20, $eagerItem->checked_out_quantity);
    }

    public function test_checked_out_quantity_consistent_between_eager_and_query_paths(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Mix of regular, tracking-only, and returned checkouts
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 25,
            'checked_out_at' => now(),
            'is_tracking_only' => false,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 10,
            'checked_out_at' => now(),
            'is_tracking_only' => true,
        ]);

        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 5,
            'checked_out_at' => now()->subDays(1),
            'returned_at' => now(),
        ]);

        // Query path (no eager-loading)
        $freshItem = $item->fresh();
        $queryResult = $freshItem->checked_out_quantity;

        // Eager-loaded path
        $eagerItem = Item::with('activeCheckouts')->find($item->id);
        $eagerResult = $eagerItem->checked_out_quantity;

        $this->assertEquals($queryResult, $eagerResult);
        $this->assertEquals(25, $eagerResult);
    }

    public function test_checked_out_quantity_zero_when_no_checkouts_eager_loaded(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        $eagerItem = Item::with('activeCheckouts')->find($item->id);

        $this->assertEquals(0, $eagerItem->checked_out_quantity);
    }

    // ==========================================
    // storage_location_display with eager-loaded storageLocations
    // ==========================================

    public function test_storage_location_display_uses_eager_loaded_storage_locations(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'storage_location' => 'Shelf A',
        ]);

        $storageA = StorageLocation::create([
            'location_id' => $location->id,
            'name' => 'Aisle 1',
            'path' => 'Aisle 1',
            'depth' => 0,
        ]);

        $storageB = StorageLocation::create([
            'location_id' => $location->id,
            'name' => 'Shelf B',
            'path' => 'Aisle 1 > Shelf B',
            'depth' => 1,
            'parent_id' => $storageA->id,
        ]);

        $item->storageLocations()->attach([$storageA->id, $storageB->id]);

        $eagerItem = Item::with('storageLocations')->find($item->id);

        $this->assertTrue($eagerItem->relationLoaded('storageLocations'));
        // Should use hierarchical paths, not the freeform text
        $this->assertStringContainsString('Aisle 1', $eagerItem->storage_location_display);
        $this->assertStringContainsString('Aisle 1 > Shelf B', $eagerItem->storage_location_display);
    }

    public function test_storage_location_display_falls_back_to_freeform_text(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'storage_location' => 'Back Room Cabinet',
        ]);

        $eagerItem = Item::with('storageLocations')->find($item->id);

        // No hierarchical storage locations attached — should fall back to freeform text
        $this->assertEquals('Back Room Cabinet', $eagerItem->storage_location_display);
    }

    // ==========================================
    // on_order_quantity precomputed attribute path
    // ==========================================

    public function test_on_order_quantity_uses_precomputed_value_when_set(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 50,
        ]);

        // Manually set the precomputed attribute
        $item->setAttribute('precomputed_on_order_quantity', 42);

        $this->assertEquals(42, $item->on_order_quantity);
    }

    public function test_on_order_quantity_falls_back_to_query_when_not_precomputed(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 50,
        ]);

        $po = PurchaseOrder::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 20,
            'quantity_received' => 5,
        ]);

        // No precomputed value — should fall back to per-item query
        $this->assertEquals(15, $item->fresh()->on_order_quantity);
    }

    // ==========================================
    // precomputeOnOrderQuantities() batch method
    // ==========================================

    public function test_precompute_handles_empty_collection(): void
    {
        $items = Item::query()->whereRaw('1 = 0')->get();

        // Should not throw on empty collection
        Item::precomputeOnOrderQuantities($items);

        $this->assertTrue(true); // No exception = pass
    }

    public function test_precompute_sets_attribute_on_items_with_purchase_orders(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $user = User::factory()->create();

        $itemA = $location->items()->create([
            'name' => 'Item A',
            'quantity_on_hand' => 100,
        ]);
        $itemB = $location->items()->create([
            'name' => 'Item B',
            'quantity_on_hand' => 50,
        ]);

        $po = PurchaseOrder::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $itemA->id,
            'item_name' => 'Item A',
            'quantity_ordered' => 30,
            'quantity_received' => 10,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $itemB->id,
            'item_name' => 'Item B',
            'quantity_ordered' => 20,
            'quantity_received' => 0,
        ]);

        $items = Item::whereIn('id', [$itemA->id, $itemB->id])->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(20, $items->firstWhere('id', $itemA->id)->on_order_quantity);
        $this->assertEquals(20, $items->firstWhere('id', $itemB->id)->on_order_quantity);
    }

    public function test_precompute_sets_attribute_on_items_with_inbound_transfers(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $destItem = $locationA->items()->create([
            'name' => 'Dest Item',
            'quantity_on_hand' => 50,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 15,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'quantity' => 15,
            'transfer_type' => 'permanent',
        ]);

        $items = Item::where('id', $destItem->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(15, $items->first()->on_order_quantity);
    }

    public function test_precompute_handles_merge_with_item_id(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $destItem = $locationA->items()->create([
            'name' => 'Dest Item',
            'quantity_on_hand' => 50,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'approved',
            'quantity_requested' => 10,
            'quantity_approved' => 10,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'merge_with_item_id' => $destItem->id,
            'quantity' => 10,
            'quantity_approved' => 10,
            'transfer_type' => 'permanent',
        ]);

        $items = Item::where('id', $destItem->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(10, $items->first()->on_order_quantity);
    }

    public function test_precompute_inbound_transfer_counted_once_when_dest_id_and_name_match_same_item(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $destItem = $locationA->items()->create([
            'name' => 'Unique Dest Name',
            'quantity_on_hand' => 50,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 7,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'destination_item_name' => $destItem->name,
            'quantity' => 7,
            'transfer_type' => 'permanent',
        ]);

        $items = Item::where('id', $destItem->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(7, $items->first()->on_order_quantity);
    }

    public function test_precompute_name_matched_inbound_transfer_only_counts_at_destination_location(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $sharedName = 'Same Name Widget';

        $itemAtA = $locationA->items()->create([
            'name' => $sharedName,
            'quantity_on_hand' => 10,
        ]);
        $itemAtB = $locationB->items()->create([
            'name' => $sharedName,
            'quantity_on_hand' => 20,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 5,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_name' => $sharedName,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        $items = Item::whereIn('id', [$itemAtA->id, $itemAtB->id])->orderBy('id')->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(5, $items->firstWhere('id', $itemAtA->id)->on_order_quantity);
        $this->assertEquals(0, $items->firstWhere('id', $itemAtB->id)->on_order_quantity);

        $this->assertEquals(5, $itemAtA->fresh()->on_order_quantity);
        $this->assertEquals(0, $itemAtB->fresh()->on_order_quantity);
    }

    public function test_precompute_excludes_loan_transfers(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $destItem = $locationA->items()->create([
            'name' => 'Dest Item',
            'quantity_on_hand' => 50,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 10,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'quantity' => 10,
            'transfer_type' => 'loan', // Loans should not count
            'expected_return_at' => now()->addDays(7),
        ]);

        $items = Item::where('id', $destItem->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(0, $items->first()->on_order_quantity);
    }

    public function test_precompute_excludes_completed_and_cancelled_orders(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 50,
        ]);

        // Received PO — should NOT count
        $receivedPo = PurchaseOrder::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'received',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $receivedPo->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 30,
            'quantity_received' => 30,
        ]);

        // Active PO — should count
        $activePo = PurchaseOrder::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $activePo->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 10,
            'quantity_received' => 0,
        ]);

        $items = Item::where('id', $item->id)->get();
        Item::precomputeOnOrderQuantities($items);

        // Only the active PO should count (10), not the received one
        $this->assertEquals(10, $items->first()->on_order_quantity);
    }

    public function test_precompute_results_match_per_item_accessor(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $locationA->id]);
        $user = User::factory()->create();

        $itemA = $locationA->items()->create([
            'name' => 'Item A',
            'quantity_on_hand' => 100,
        ]);
        $itemB = $locationA->items()->create([
            'name' => 'Item B',
            'quantity_on_hand' => 80,
        ]);

        // PO for item A
        $po = PurchaseOrder::create([
            'location_id' => $locationA->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $itemA->id,
            'item_name' => 'Item A',
            'quantity_ordered' => 25,
            'quantity_received' => 5,
        ]);

        // Inbound transfer for item B
        $sourceItem = $locationB->items()->create([
            'name' => 'Source for B',
            'quantity_on_hand' => 200,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'pending',
            'quantity_requested' => 12,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $itemB->id,
            'quantity' => 12,
            'transfer_type' => 'permanent',
        ]);

        // Get per-item query results (the fallback path)
        $queryResultA = $itemA->fresh()->on_order_quantity;
        $queryResultB = $itemB->fresh()->on_order_quantity;

        // Get batch-computed results
        $items = Item::whereIn('id', [$itemA->id, $itemB->id])->get();
        Item::precomputeOnOrderQuantities($items);
        $batchResultA = $items->firstWhere('id', $itemA->id)->on_order_quantity;
        $batchResultB = $items->firstWhere('id', $itemB->id)->on_order_quantity;

        $this->assertEquals($queryResultA, $batchResultA);
        $this->assertEquals($queryResultB, $batchResultB);
        $this->assertEquals(20, $batchResultA); // 25 ordered - 5 received
        $this->assertEquals(12, $batchResultB); // 12 inbound transfer
    }

    public function test_precompute_with_combined_purchase_orders_and_transfers(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $locationA->id]);
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Combined Item',
            'quantity_on_hand' => 50,
        ]);

        // PO for 30 ordered, 10 received = 20 remaining
        $po = PurchaseOrder::create([
            'location_id' => $locationA->id,
            'vendor_id' => $vendor->id,
            'status' => 'partially_received',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'item_name' => 'Combined Item',
            'quantity_ordered' => 30,
            'quantity_received' => 10,
        ]);

        // Inbound transfer for 8 units
        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'approved',
            'quantity_requested' => 8,
            'quantity_approved' => 8,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $item->id,
            'quantity' => 8,
            'quantity_approved' => 8,
            'transfer_type' => 'permanent',
        ]);

        $items = Item::where('id', $item->id)->get();
        Item::precomputeOnOrderQuantities($items);

        // 20 from PO + 8 from transfer = 28
        $this->assertEquals(28, $items->first()->on_order_quantity);
    }

    public function test_precompute_uses_approved_quantity_when_available(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $destItem = $locationA->items()->create([
            'name' => 'Dest Item',
            'quantity_on_hand' => 50,
        ]);

        $sourceItem = $locationB->items()->create([
            'name' => 'Source Item',
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::create([
            'source_location_id' => $locationB->id,
            'destination_location_id' => $locationA->id,
            'status' => 'approved',
            'quantity_requested' => 20,
            'quantity_approved' => 15,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $sourceItem->id,
            'destination_item_id' => $destItem->id,
            'quantity' => 20,
            'quantity_approved' => 15, // Less than requested
            'transfer_type' => 'permanent',
        ]);

        $items = Item::where('id', $destItem->id)->get();
        Item::precomputeOnOrderQuantities($items);

        // Should use approved (15), not requested (20)
        $this->assertEquals(15, $items->first()->on_order_quantity);
    }

    public function test_precompute_item_with_no_orders_gets_zero(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'No Orders Item',
            'quantity_on_hand' => 50,
        ]);

        $items = Item::where('id', $item->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $this->assertEquals(0, $items->first()->on_order_quantity);
    }

    // ==========================================
    // available_quantity with eager-loaded relations
    // ==========================================

    public function test_available_quantity_correct_with_all_relations_eager_loaded(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Active checkout for 20
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 20,
            'checked_out_at' => now(),
        ]);

        // Pending outgoing transfer for 15
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 15,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 15,
            'transfer_type' => 'permanent',
        ]);

        // Load item with all relations eager-loaded (as TransferController does)
        $eagerItem = Item::with([
            'activeCheckouts',
            'outgoingTransferItems' => function ($query) {
                $query->whereHas('transfer', function ($q) {
                    $q->where('status', 'pending');
                })
                ->where(function ($q) {
                    $q->where('transfer_type', 'permanent')
                      ->orWhere(function ($subQ) {
                          $subQ->where('transfer_type', 'loan')
                               ->whereNull('actual_return_at');
                      });
                })
                ->with('transfer:id,status');
            }
        ])->find($item->id);

        // available = 100 - 20 (checked out) - 15 (pending transfer) = 65
        $this->assertEquals(20, $eagerItem->checked_out_quantity);
        $this->assertEquals(15, $eagerItem->pending_transfer_quantity);
        $this->assertEquals(65, $eagerItem->available_quantity);

        // Verify it matches the query path
        $freshItem = $item->fresh();
        $this->assertEquals($freshItem->available_quantity, $eagerItem->available_quantity);
    }

    // ==========================================
    // Serialization — internal attributes hidden
    // ==========================================

    public function test_precomputed_on_order_quantity_is_hidden_from_serialization(): void
    {
        $location = Location::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 50,
        ]);

        $item->setAttribute('precomputed_on_order_quantity', 42);

        $array = $item->toArray();

        // The internal attribute should not appear in serialized output
        $this->assertArrayNotHasKey('precomputed_on_order_quantity', $array);
        // But the accessor should still work
        $this->assertEquals(42, $item->on_order_quantity);
    }

    public function test_precomputed_on_order_quantity_hidden_after_batch_precompute(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $user = User::factory()->create();

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 50,
        ]);

        $po = PurchaseOrder::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            'status' => 'ordered',
            'order_date' => now(),
            'ordered_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity_ordered' => 20,
            'quantity_received' => 5,
        ]);

        $items = Item::where('id', $item->id)->get();
        Item::precomputeOnOrderQuantities($items);

        $serialized = $items->first()->toArray();

        // Internal attribute should not leak into JSON
        $this->assertArrayNotHasKey('precomputed_on_order_quantity', $serialized);
        // on_order_quantity appended attribute should still work correctly
        $this->assertArrayHasKey('on_order_quantity', $serialized);
        $this->assertEquals(15, $serialized['on_order_quantity']);
    }
}
