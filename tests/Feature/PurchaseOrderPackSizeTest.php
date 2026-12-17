<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Purchase orders and receiving in vendor packs (#253, parts 4 and 5).
 * Quantities on a PO line stay in single units; the line keeps the pack size it was
 * ordered with, and receiving can be entered as packs plus loose units.
 */
class PurchaseOrderPackSizeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Item $item;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');

        $this->item = $this->location->items()->create([
            'name' => 'M3 Screw',
            'quantity_on_hand' => 0,
            'consumable' => true,
            'cost' => 0.40,
        ]);
        $this->vendor = Vendor::factory()->create(['location_id' => $this->location->id]);
        $this->item->vendors()->attach($this->vendor->id, ['pack_size' => 25]);
    }

    private function storeOrder(array $line, array $extra = []): PurchaseOrder
    {
        $this->actingAs($this->user)
            ->post(route('locations.purchase-orders.store', $this->location), array_merge([
                'vendor_id' => $this->vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [array_merge([
                    'item_id' => $this->item->id,
                    'item_name' => $this->item->name,
                    'unit_cost' => 0.40,
                ], $line)],
            ], $extra))
            ->assertSessionHasNoErrors();

        return PurchaseOrder::latest('id')->firstOrFail();
    }

    /** A 25-pack line: 2 packs = 50 units, already marked as ordered. */
    private function packedLine(array $attributes = []): PurchaseOrderItem
    {
        $order = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $this->vendor->id,
            'status' => PurchaseOrder::STATUS_ORDERED,
            'ordered_by' => $this->user->id,
        ]);

        return PurchaseOrderItem::factory()->create(array_merge([
            'purchase_order_id' => $order->id,
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'quantity_ordered' => 50,
            'quantity_received' => 0,
            'pack_size' => 25,
            'packs_ordered' => 2,
            'unit_cost' => 0.40,
        ], $attributes));
    }

    private function receive(PurchaseOrderItem $line, array $data)
    {
        return $this->actingAs($this->user)->post(
            route('locations.purchase-orders.process-receive', [$this->location, $line->purchase_order_id]),
            ['items' => [array_merge(['id' => $line->id], $data)]],
        );
    }

    private function unreceive(PurchaseOrderItem $line, array $data)
    {
        return $this->actingAs($this->user)->post(
            route('locations.purchase-orders.process-unreceive', [$this->location, $line->purchase_order_id]),
            ['items' => [array_merge(['id' => $line->id], $data)]],
        );
    }

    // ========== Part 4: purchase orders ==========

    public function test_an_order_from_a_shopping_list_line_records_the_pack_size_packs_and_units(): void
    {
        $listItem = $this->location->shoppingListItems()->create([
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'quantity' => 30,
            'vendor_id' => $this->vendor->id,
            'added_by' => $this->user->id,
        ]);

        // The create form gets the units needed and the item's pack size per vendor.
        $this->actingAs($this->user)
            ->get(route('locations.purchase-orders.create', [$this->location, 'shopping_list_items' => $listItem->id]))
            ->assertInertia(fn ($page) => $page
                ->where('selectedItems.0.quantity', 30)
                ->where("selectedItems.0.pack_sizes.{$this->vendor->id}", 25)
            );

        $order = $this->storeOrder(
            ['quantity_ordered' => 50, 'packs_ordered' => 2, 'pack_size' => 25],
            ['shopping_list_item_ids' => [$listItem->id]],
        );

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 25,
            'packs_ordered' => 2,
            'quantity_ordered' => 50,
            'unit_cost' => 0.40,
        ]);
    }

    public function test_units_asked_for_are_rounded_up_to_whole_packs(): void
    {
        $order = $this->storeOrder(['quantity_ordered' => 30]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 25,
            'packs_ordered' => 2,
            'quantity_ordered' => 50,
        ]);
    }

    public function test_packs_entered_decide_the_units_ordered(): void
    {
        // A stale unit count from the form can't disagree with the packs.
        $order = $this->storeOrder(['quantity_ordered' => 7, 'packs_ordered' => 3, 'pack_size' => 25]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'packs_ordered' => 3,
            'quantity_ordered' => 75,
        ]);
    }

    public function test_a_line_added_by_hand_rounds_the_units_typed_not_the_forms_default_pack(): void
    {
        // A hand-added line starts as 1 pack of 1 and picking the item doesn't change that,
        // so the form sends packs_ordered 1 next to the 30 units typed.
        $order = $this->storeOrder(['quantity_ordered' => 30, 'packs_ordered' => 1, 'pack_size' => 1]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 25,
            'packs_ordered' => 2,
            'quantity_ordered' => 50,
        ]);
    }

    public function test_packs_counted_in_an_old_pack_size_fall_back_to_the_units(): void
    {
        // The page loaded with packs of 10 (3 packs = 30 units); the vendor link is now 25.
        $order = $this->storeOrder(['quantity_ordered' => 30, 'packs_ordered' => 3, 'pack_size' => 10]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 25,
            'packs_ordered' => 2,
            'quantity_ordered' => 50,
        ]);
    }

    public function test_packs_without_a_pack_size_fall_back_to_the_units(): void
    {
        $order = $this->storeOrder(['quantity_ordered' => 30, 'packs_ordered' => 1]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'packs_ordered' => 2,
            'quantity_ordered' => 50,
        ]);
    }

    public function test_a_line_added_by_hand_while_editing_rounds_the_units_typed(): void
    {
        $line = $this->packedLine();

        $this->actingAs($this->user)
            ->patch(route('locations.purchase-orders.update', [$this->location, $line->purchase_order_id]), [
                'vendor_id' => $this->vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [
                    ['id' => $line->id, 'item_id' => $this->item->id, 'item_name' => $this->item->name,
                        'quantity_ordered' => 50, 'packs_ordered' => 2, 'pack_size' => 25],
                    ['item_id' => $this->item->id, 'item_name' => $this->item->name,
                        'quantity_ordered' => 30, 'packs_ordered' => 1, 'pack_size' => 1],
                ],
            ])
            ->assertSessionHasNoErrors();

        $newLine = PurchaseOrderItem::where('purchase_order_id', $line->purchase_order_id)
            ->whereKeyNot($line->id)->firstOrFail();
        $this->assertSame(25, $newLine->pack_size);
        $this->assertSame(2, $newLine->packs_ordered);
        $this->assertSame(50, $newLine->quantity_ordered);
        $this->assertSame(50, $line->fresh()->quantity_ordered);
    }

    public function test_items_sold_individually_order_exactly_what_was_asked(): void
    {
        $this->item->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 1]);

        $order = $this->storeOrder(['quantity_ordered' => 7]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 1,
            'packs_ordered' => 7,
            'quantity_ordered' => 7,
        ]);
    }

    public function test_lines_not_linked_to_an_item_are_ordered_as_single_units(): void
    {
        $order = $this->storeOrder(['item_id' => null, 'item_name' => 'Something else', 'quantity_ordered' => 4]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $order->id,
            'pack_size' => 1,
            'quantity_ordered' => 4,
        ]);
    }

    public function test_changing_the_items_pack_size_does_not_change_an_open_order(): void
    {
        $line = $this->packedLine();
        $this->item->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 100]);

        // Editing the order keeps the line's own pack size.
        $this->actingAs($this->user)
            ->patch(route('locations.purchase-orders.update', [$this->location, $line->purchase_order_id]), [
                'vendor_id' => $this->vendor->id,
                'order_date' => now()->format('Y-m-d'),
                'items' => [[
                    'id' => $line->id,
                    'item_id' => $this->item->id,
                    'item_name' => $this->item->name,
                    'quantity_ordered' => 75,
                    'packs_ordered' => 3,
                    'pack_size' => 25,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame(25, $line->pack_size);
        $this->assertSame(3, $line->packs_ordered);
        $this->assertSame(75, $line->quantity_ordered);
    }

    public function test_the_order_page_includes_each_lines_pack_size(): void
    {
        $line = $this->packedLine();

        $this->actingAs($this->user)
            ->get(route('locations.purchase-orders.show', [$this->location, $line->purchase_order_id]))
            ->assertInertia(fn ($page) => $page
                ->where('order.items.0.pack_size', 25)
                ->where('order.items.0.packs_ordered', 2)
                ->where('order.items.0.quantity_ordered', 50)
            );
    }

    // ========== Part 5: receiving and un-receiving ==========

    public function test_receiving_two_packs_adds_fifty_units(): void
    {
        $line = $this->packedLine();

        $this->receive($line, ['packs_to_receive' => 2, 'loose_units' => 0])->assertSessionHasNoErrors();

        $this->assertSame(50, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(50, $line->fresh()->quantity_received);
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $line->purchaseOrder->fresh()->status);
    }

    public function test_receiving_a_pack_plus_loose_units_leaves_the_rest_on_the_order(): void
    {
        $line = $this->packedLine();

        $this->receive($line, ['packs_to_receive' => 1, 'loose_units' => 10])->assertSessionHasNoErrors();

        $this->assertSame(35, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(15, $line->fresh()->remaining_quantity);
    }

    public function test_cannot_receive_more_packs_than_remain(): void
    {
        $line = $this->packedLine();

        $this->receive($line, ['packs_to_receive' => 3])
            ->assertSessionHasErrors('items.0.quantity_to_receive');

        $this->assertSame(0, $this->item->fresh()->quantity_on_hand);
    }

    public function test_receiving_plain_units_still_works(): void
    {
        $line = $this->packedLine();

        $this->receive($line, ['quantity_to_receive' => 20])->assertSessionHasNoErrors();

        $this->assertSame(20, $this->item->fresh()->quantity_on_hand);
    }

    public function test_receiving_packs_into_a_split_item_keeps_storage_locations_in_sync(): void
    {
        $this->location->update(['storage_location_mode' => 'hierarchy']);
        $pit = $this->location->storageLocations()->create(['name' => 'Pit', 'sort_order' => 0]);
        $backstock = $this->location->storageLocations()->create(['name' => 'Backstock', 'sort_order' => 1]);
        $this->item->update(['quantity_split_by_location' => true, 'quantity_on_hand' => 5]);
        $this->item->storageLocations()->attach([$pit->id => ['quantity' => 5], $backstock->id => ['quantity' => 0]]);
        $line = $this->packedLine();

        $this->receive($line, ['packs_to_receive' => 1, 'loose_units' => 3, 'storage_location_id' => $backstock->id])
            ->assertSessionHasNoErrors();

        $item = $this->item->fresh();
        $this->assertSame(33, $item->quantity_on_hand);
        $this->assertDatabaseHas('item_storage_location', ['item_id' => $item->id, 'storage_location_id' => $backstock->id, 'quantity' => 28]);
        $this->assertEquals(33, DB::table('item_storage_location')->where('item_id', $item->id)->sum('quantity'));

        // The stock ledger records the units received, at the per-unit cost.
        $movement = StockMovement::where('item_id', $item->id)->latest('id')->firstOrFail();
        $this->assertSame(28, (int) $movement->quantity);
        $this->assertSame($backstock->id, $movement->to_storage_location_id);
        $this->assertEquals(0.40, (float) $movement->unit_cost);
    }

    public function test_un_receiving_uses_the_lines_pack_size_even_after_the_item_changes(): void
    {
        $line = $this->packedLine();
        $this->receive($line, ['packs_to_receive' => 2])->assertSessionHasNoErrors();

        // The vendor now sells 100-packs; the order was for 25-packs.
        $this->item->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 100]);

        $this->unreceive($line, ['packs_to_unreceive' => 1, 'loose_units' => 5])->assertSessionHasNoErrors();

        $this->assertSame(20, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(20, $line->fresh()->quantity_received);
    }

    public function test_cannot_un_receive_more_than_was_received(): void
    {
        $line = $this->packedLine(['quantity_received' => 25]);
        $this->item->update(['quantity_on_hand' => 25]);
        $line->purchaseOrder->update(['status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED]);

        $this->unreceive($line, ['packs_to_unreceive' => 2])
            ->assertSessionHasErrors('items.0.quantity_to_unreceive');

        $this->assertSame(25, $this->item->fresh()->quantity_on_hand);
    }

    public function test_receive_and_un_receive_pages_include_the_pack_size(): void
    {
        $line = $this->packedLine(['quantity_received' => 25]);
        $line->purchaseOrder->update(['status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED]);

        $this->actingAs($this->user)
            ->get(route('locations.purchase-orders.receive', [$this->location, $line->purchase_order_id]))
            ->assertInertia(fn ($page) => $page->where('order.items.0.pack_size', 25));

        $this->actingAs($this->user)
            ->get(route('locations.purchase-orders.unreceive', [$this->location, $line->purchase_order_id]))
            ->assertInertia(fn ($page) => $page->where('order.items.0.pack_size', 25));
    }
}
