<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\LowStockBatchNotification;
use App\Notifications\LowStockNotification;
use App\Services\PackConversionService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Merging an item counted in packs into the singles item for the same part (pack size
 * transition, #253): items:convert-to-units --merge-into and `merge` rows in the CSV.
 */
class PackItemMergeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Vendor $vendor;

    private Item $pack;

    private Item $singles;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');
        $this->vendor = Vendor::factory()->create(['location_id' => $this->location->id]);

        // 6 packs of 100 at $4.99, and 72 loose at 5 cents.
        $this->pack = $this->item(['name' => 'Rivet, 3/16” (100-Pack)', 'quantity_on_hand' => 6, 'price' => 4.99, 'cost' => 4.99]);
        $this->pack->vendors()->attach($this->vendor->id, ['vendor_sku' => 'RIV-100', 'product_link' => 'https://example.com/pack']);
        $this->singles = $this->item(['name' => 'Rivet, 3/16"', 'quantity_on_hand' => 72, 'price' => 0.05, 'cost' => 0.05]);
        $this->singles->vendors()->attach($this->vendor->id, ['vendor_sku' => 'RIV-1', 'product_link' => 'https://example.com/single']);
    }

    private function item(array $attributes): Item
    {
        return $this->location->items()->create($attributes + ['consumable' => true]);
    }

    private function storageLocation(string $name): StorageLocation
    {
        return StorageLocation::create(['location_id' => $this->location->id, 'name' => $name, 'type' => 'shelf']);
    }

    private function merge(array $options = [], int $packSize = 100)
    {
        return $this->artisan('items:convert-to-units', $options + [
            'items' => [$this->pack->id],
            '--location' => $this->location->id,
            '--pack-size' => $packSize,
            '--merge-into' => $this->singles->id,
            '--force' => true,
            '--user-id' => $this->user->id,
        ]);
    }

    private function assertNothingChanged(): void
    {
        $this->assertNotSoftDeleted($this->pack);
        $this->assertSame(6, $this->pack->fresh()->quantity_on_hand);
        $this->assertSame(72, $this->singles->fresh()->quantity_on_hand);
    }

    private function transferLine(string $status, array $attributes): TransferItem
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->location->id,
            'destination_location_id' => Location::factory()->create()->id,
            'status' => $status,
        ]);

        return TransferItem::factory()->create($attributes + ['transfer_id' => $transfer->id, 'source_item_id' => $this->pack->id]);
    }

    public function test_moves_the_converted_stock_to_the_singles_item_and_deletes_the_pack_item(): void
    {
        $this->merge()->assertSuccessful();

        $singles = $this->singles->fresh();
        $this->assertSame(672, $singles->quantity_on_hand);
        $this->assertSame('Rivet, 3/16"', $singles->name);
        $this->assertEquals('0.0500', $singles->price);
        $this->assertEquals('0.0500', $singles->cost);

        $this->assertSoftDeleted($this->pack);
        $this->assertSame(0, Item::withTrashed()->find($this->pack->id)->quantity_on_hand);

        $history = ItemHistory::where('event_type', PackConversionService::MERGE_HISTORY_EVENT)->get()->keyBy('item_id');
        $this->assertCount(2, $history);
        $this->assertSame(-6, $history[$this->pack->id]->quantity_change);
        $this->assertSame(600, $history[$this->singles->id]->quantity_change);
        $this->assertSame($this->user->id, $history[$this->singles->id]->user_id);

        $backup = json_decode(Storage::disk('local')->get(Storage::disk('local')->files('pack-size-transition')[0]), true);
        $this->assertSame($this->pack->id, $backup['item']['id']);
        $this->assertSame($this->singles->id, $backup['merged_into']['id']);
        $this->assertSame([72, 672], $backup['merged_into_changes']['quantity_on_hand']);
    }

    public function test_a_vendor_link_that_starts_ordering_packs_takes_the_packs_part_number_and_link(): void
    {
        $this->merge()->assertSuccessful();

        $link = $this->singles->vendors()->sole()->pivot;
        $this->assertSame(100, (int) $link->pack_size);
        $this->assertSame('RIV-100', $link->vendor_sku);
        $this->assertSame('https://example.com/pack', $link->product_link);
    }

    public function test_warns_when_a_link_gets_a_pack_size_but_keeps_the_singles_product_link(): void
    {
        $this->pack->vendors()->updateExistingPivot($this->vendor->id, ['product_link' => null]);

        $this->merge(['--dry-run' => true])->expectsOutputToContain('has no product link for it')->assertSuccessful();
        $this->merge()->assertSuccessful();

        $link = $this->singles->vendors()->sole()->pivot;
        $this->assertSame(100, (int) $link->pack_size);
        $this->assertSame('RIV-100', $link->vendor_sku);
        $this->assertSame('https://example.com/single', $link->product_link);
    }

    public function test_no_product_link_warning_when_the_pack_item_has_its_own(): void
    {
        $this->merge(['--dry-run' => true])->doesntExpectOutputToContain('orders will come up short')->assertSuccessful();
    }

    public function test_a_pack_size_already_on_the_singles_item_is_kept(): void
    {
        $this->singles->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 50]);

        $this->merge()->expectsOutputToContain('already has packs of 50')->assertSuccessful();

        $link = $this->singles->vendors()->sole()->pivot;
        $this->assertSame(50, (int) $link->pack_size);
        $this->assertSame('RIV-1', $link->vendor_sku);
    }

    public function test_with_several_vendors_no_pack_size_is_guessed(): void
    {
        $other = Vendor::factory()->create(['location_id' => $this->location->id]);
        $this->pack->vendors()->attach($other->id, ['vendor_sku' => 'OTHER']);

        $this->merge()->expectsOutputToContain('lists several vendors')->assertSuccessful();

        $links = $this->singles->vendors()->get()->keyBy('id');
        $this->assertSame(1, (int) $links[$this->vendor->id]->pivot->pack_size);
        $this->assertSame('RIV-1', $links[$this->vendor->id]->pivot->vendor_sku);
        // The vendor the singles item didn't have is added, so nothing is lost.
        $this->assertSame(1, (int) $links[$other->id]->pivot->pack_size);
        $this->assertSame('OTHER', $links[$other->id]->pivot->vendor_sku);
    }

    public function test_with_several_vendors_the_named_one_gets_the_pack_size(): void
    {
        $other = Vendor::factory()->create(['location_id' => $this->location->id]);
        $this->pack->vendors()->attach($other->id);

        $this->merge(['--vendor' => [$this->vendor->id]])->assertSuccessful();

        $links = $this->singles->vendors()->get()->keyBy('id');
        $this->assertSame(100, (int) $links[$this->vendor->id]->pivot->pack_size);
        $this->assertSame(1, (int) $links[$other->id]->pivot->pack_size);
    }

    public function test_open_shopping_list_and_order_lines_move_to_the_singles_item(): void
    {
        $listLine = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id, 'item_id' => $this->pack->id, 'item_name' => $this->pack->name,
            'vendor_id' => $this->vendor->id, 'quantity' => 2, 'added_by' => $this->user->id,
        ]);
        $lines = [];
        foreach ([PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_RECEIVED] as $status) {
            $order = PurchaseOrder::factory()->create([
                'location_id' => $this->location->id, 'vendor_id' => $this->vendor->id, 'status' => $status, 'ordered_by' => $this->user->id,
            ]);
            $lines[$status] = PurchaseOrderItem::factory()->create([
                'purchase_order_id' => $order->id, 'item_id' => $this->pack->id, 'item_name' => $this->pack->name,
                'quantity_ordered' => 4, 'quantity_received' => 0, 'pack_size' => 1, 'packs_ordered' => 4, 'unit_cost' => 5.00,
            ]);
        }

        $this->merge()->assertSuccessful();

        $listLine->refresh();
        $this->assertSame($this->singles->id, $listLine->item_id);
        $this->assertSame($this->singles->name, $listLine->item_name);
        $this->assertSame(200, $listLine->quantity);
        $this->assertSame(2, $listLine->packOrder()->packs);

        $open = $lines[PurchaseOrder::STATUS_ORDERED]->refresh();
        $this->assertSame($this->singles->id, $open->item_id);
        $this->assertSame(400, $open->quantity_ordered);
        $this->assertSame(4, $open->packs_ordered);
        $this->assertSame(100, $open->pack_size);
        $this->assertEquals('0.0500', $open->unit_cost);
        $this->assertSame(400, $this->singles->fresh()->on_order_quantity);

        // Received orders are history and stay with the deleted item.
        $received = $lines[PurchaseOrder::STATUS_RECEIVED]->refresh();
        $this->assertSame($this->pack->id, $received->item_id);
        $this->assertSame(4, $received->quantity_ordered);
    }

    public function test_stock_split_by_storage_location_keeps_its_places_and_the_sum_invariant(): void
    {
        [$shelf, $drawer] = [$this->storageLocation('Shelf'), $this->storageLocation('Drawer')];
        $this->pack->update(['quantity_split_by_location' => true]);
        $this->pack->storageLocations()->attach([$shelf->id => ['quantity' => 4, 'restock_threshold' => null], $drawer->id => ['quantity' => 2, 'restock_threshold' => 1]]);
        $this->singles->update(['quantity_split_by_location' => true]);
        $this->singles->storageLocations()->attach([$shelf->id => ['quantity' => 72, 'restock_threshold' => 20]]);

        $this->merge()->assertSuccessful();

        $singles = $this->singles->fresh();
        $this->assertEquals([$shelf->id => 472, $drawer->id => 200], $singles->pivotQuantities());
        $this->assertSame(672, $singles->quantity_on_hand);
        $thresholds = $singles->storageLocations->mapWithKeys(fn ($l) => [$l->id => $l->pivot->restock_threshold]);
        $this->assertEquals([$shelf->id => 20, $drawer->id => 100], $thresholds->all());

        $this->assertSame(600, (int) StockMovement::where('item_id', $this->singles->id)->sum('quantity'));
        $this->assertSame(6, (int) StockMovement::where('item_id', $this->pack->id)->whereNotNull('from_storage_location_id')->sum('quantity'));
        $this->assertSame(0, array_sum(Item::withTrashed()->find($this->pack->id)->pivotQuantities()));
    }

    public function test_empty_storage_locations_keep_their_link_and_threshold(): void
    {
        [$shelf, $drawer] = [$this->storageLocation('Shelf'), $this->storageLocation('Drawer')];
        $this->pack->update(['quantity_split_by_location' => true]);
        $this->pack->storageLocations()->attach($shelf->id, ['quantity' => 6]);
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0, 'restock_threshold' => 1]);
        $this->singles->update(['quantity_split_by_location' => true]);
        $this->singles->storageLocations()->attach($shelf->id, ['quantity' => 72]);

        $this->merge()->assertSuccessful();

        $this->assertEquals([$shelf->id => 672, $drawer->id => 0], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(100, (int) $this->singles->storageLocations()->find($drawer->id)->pivot->restock_threshold);
    }

    public function test_an_out_of_stock_pack_item_still_passes_on_its_storage_locations(): void
    {
        $drawer = $this->storageLocation('Drawer');
        $this->pack->update(['quantity_on_hand' => 0, 'quantity_split_by_location' => true]);
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0, 'restock_threshold' => 2]);
        $this->singles->update(['quantity_on_hand' => 0, 'quantity_split_by_location' => true]);

        $this->merge()->assertSuccessful();

        $this->assertSame([$drawer->id => 0], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(200, (int) $this->singles->storageLocations()->find($drawer->id)->pivot->restock_threshold);
    }

    public function test_an_out_of_stock_unsplit_pack_item_links_its_storage_location(): void
    {
        $drawer = $this->storageLocation('Drawer');
        $this->pack->update(['quantity_on_hand' => 0]);
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0]);

        $this->merge()->assertSuccessful();

        $this->assertSame([$drawer->id => 0], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(72, $this->singles->fresh()->quantity_on_hand);
    }

    public function test_warns_about_partly_received_orders_when_the_singles_item_is_split(): void
    {
        $shelf = $this->storageLocation('Shelf');
        $this->singles->update(['quantity_split_by_location' => true]);
        $this->singles->storageLocations()->attach($shelf->id, ['quantity' => 72]);
        $order = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id, 'vendor_id' => $this->vendor->id, 'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED, 'ordered_by' => $this->user->id,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id, 'item_id' => $this->pack->id, 'item_name' => $this->pack->name,
            'quantity_ordered' => 4, 'quantity_received' => 2, 'pack_size' => 1, 'packs_ordered' => 4, 'unit_cost' => 5.00,
        ]);

        $this->merge(['--dry-run' => true])->expectsOutputToContain("Partly received on purchase order(s) #{$order->id}")->assertSuccessful();
    }

    public function test_warns_about_categories_and_rounding_when_filling_a_blank_price(): void
    {
        $this->pack->categories()->attach(Category::create(['location_id' => $this->location->id, 'name' => 'Rivets'])->id);
        $this->pack->update(['price' => 8.99, 'cost' => 8.99]);
        $this->singles->update(['price' => null]);

        $this->merge(['--dry-run' => true], packSize: 1000)
            ->expectsOutputToContain('Price: $8.99')
            ->expectsOutputToContain('Stays with the deleted pack item: categories')
            ->doesntExpectOutputToContain('Cost: $8.99')
            ->assertSuccessful();
    }

    public function test_refuses_a_pack_item_that_an_open_transfer_merges_into(): void
    {
        $line = $this->transferLine('approved', ['transfer_type' => 'permanent', 'source_item_id' => null]);
        $line->transfer->update(['merge_with_item_id' => $this->pack->id]);

        $this->merge()->expectsOutputToContain('On open transfer')->assertFailed();

        $this->assertNothingChanged();
    }

    public function test_an_unsplit_pack_item_goes_to_its_one_storage_location(): void
    {
        [$shelf, $drawer] = [$this->storageLocation('Shelf'), $this->storageLocation('Drawer')];
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0]);
        $this->singles->update(['quantity_split_by_location' => true]);
        $this->singles->storageLocations()->attach($shelf->id, ['quantity' => 72]);

        $this->merge()->assertSuccessful();

        $this->assertEquals([$shelf->id => 72, $drawer->id => 600], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(672, $this->singles->fresh()->quantity_on_hand);
    }

    public function test_an_unsplit_singles_item_is_linked_to_where_the_packs_are_kept(): void
    {
        $drawer = $this->storageLocation('Drawer');
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0]);

        $this->merge()->assertSuccessful();

        $this->assertSame([$drawer->id => 0], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(672, $this->singles->fresh()->quantity_on_hand);
    }

    public function test_refuses_a_split_singles_item_with_nowhere_to_put_the_stock(): void
    {
        $this->singles->update(['quantity_split_by_location' => true]);

        $this->merge()->expectsOutputToContain('no location to put this stock in')->assertFailed();

        $this->assertNothingChanged();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->merge(['--dry-run' => true])->expectsOutputToContain('72 → 672')->assertSuccessful();

        $this->assertNothingChanged();
        $this->assertSame(1, (int) $this->singles->vendors()->sole()->pivot->pack_size);
        $this->assertSame([], Storage::disk('local')->files('pack-size-transition'));
    }

    public function test_confirmation_says_the_pack_item_is_deleted(): void
    {
        $this->merge(['--force' => false])
            ->expectsConfirmation('Convert the 1 ready item(s)? 1 of them will be merged into another item and deleted. Blocked items are skipped.', 'no')
            ->assertSuccessful();

        $this->assertNothingChanged();
    }

    public function test_a_price_too_long_to_round_exactly_does_not_block_a_merge(): void
    {
        $this->pack->update(['price' => 8.99, 'cost' => 8.99]);

        $this->merge(packSize: 1000)->assertSuccessful();

        $this->assertSame(6072, $this->singles->fresh()->quantity_on_hand);
    }

    public function test_warns_when_the_prices_do_not_match(): void
    {
        $this->singles->update(['price' => 0.16]);

        $this->merge(['--dry-run' => true])->expectsOutputToContain('Check that both are the same part')->assertSuccessful();
    }

    public function test_refuses_stock_that_is_checked_out_in_transfer_or_on_loan(): void
    {
        $checkout = ItemCheckout::factory()->create(['item_id' => $this->pack->id, 'user_id' => $this->user->id, 'quantity' => 1, 'returned_at' => null]);
        $this->merge()->expectsOutputToContain('open checkout')->assertFailed();
        $checkout->delete();

        $pending = $this->transferLine('pending', ['transfer_type' => 'permanent']);
        $this->merge()->expectsOutputToContain('On open transfer')->assertFailed();
        $pending->delete();

        $loan = $this->transferLine('completed', ['transfer_type' => 'loan', 'actual_return_at' => null]);
        $this->merge()->expectsOutputToContain('On loan through transfer')->assertFailed();
        $this->assertNothingChanged();

        $loan->update(['actual_return_at' => now()]);
        $this->merge()->assertSuccessful();
    }

    public function test_converting_without_merging_also_refuses_an_item_on_loan(): void
    {
        $this->transferLine('completed', ['transfer_type' => 'loan', 'actual_return_at' => null]);

        $this->artisan('items:convert-to-units', ['items' => [$this->pack->id], '--location' => $this->location->id, '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain('On loan through transfer')
            ->assertFailed();

        $this->assertNothingChanged();
    }

    public function test_refuses_a_singles_item_that_is_deleted_elsewhere_or_the_same_item(): void
    {
        $this->merge(['--merge-into' => $this->pack->id])->expectsOutputToContain('Cannot be merged into itself')->assertFailed();

        $elsewhere = Location::factory()->create()->items()->create(['name' => 'Rivet', 'quantity_on_hand' => 1]);
        $this->merge(['--merge-into' => $elsewhere->id])->expectsOutputToContain('belongs to another location')->assertFailed();

        $this->merge(['--merge-into' => 999999])->expectsOutputToContain('not found')->assertFailed();

        $this->singles->delete();
        $this->merge()->expectsOutputToContain('is deleted')->assertFailed();

        $this->assertSame(6, $this->pack->fresh()->quantity_on_hand);
        $this->assertSame(1, $elsewhere->fresh()->quantity_on_hand);
    }

    public function test_running_again_does_not_add_the_stock_twice(): void
    {
        $this->merge()->assertSuccessful();
        $this->merge()->expectsOutputToContain('Item is deleted')->assertFailed();

        $this->assertSame(672, $this->singles->fresh()->quantity_on_hand);
    }

    private function runCsv(string $contents, array $options = [])
    {
        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, $contents);
        $this->beforeApplicationDestroyed(fn () => unlink($csv));

        return $this->artisan('items:convert-to-units', $options + ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true]);
    }

    public function test_a_csv_can_convert_and_merge_in_one_run(): void
    {
        $second = $this->item(['name' => 'Rivet, 3/16” (50-Pack)', 'quantity_on_hand' => 1]);
        $convert = $this->item(['name' => 'Endmill (2-Pack)', 'quantity_on_hand' => 4]);
        $leave = $this->item(['name' => 'Battery (4)', 'quantity_on_hand' => 9]);

        $this->runCsv("item_id,decision,pack_size,merge_into\n"
            ."{$this->pack->id},merge,100,{$this->singles->id}\n{$second->id},Merge,50,{$this->singles->id}\n{$convert->id},convert,2,\n{$leave->id},leave,,\n")
            ->assertSuccessful();

        $this->assertSame(722, $this->singles->fresh()->quantity_on_hand);
        $this->assertSoftDeleted($second);
        $this->assertSame(8, $convert->fresh()->quantity_on_hand);
        $this->assertSame(9, $leave->fresh()->quantity_on_hand);
    }

    public function test_csv_mistakes_stop_before_changing_anything(): void
    {
        $header = "item_id,decision,pack_size,merge_into\n";
        $merge = "{$this->pack->id},merge,100,{$this->singles->id}\n";

        $this->runCsv("item_id,decision,pack_size\n{$this->pack->id},merge,100\n")->expectsOutputToContain('Line 2')->assertFailed();
        $this->runCsv($header."{$this->pack->id},merge,100,\n")->expectsOutputToContain('Line 2')->assertFailed();
        $this->runCsv($header.$merge.$merge)->expectsOutputToContain('more than once')->assertFailed();
        $this->runCsv($header.$merge."{$this->singles->id},convert,10,\n")->expectsOutputToContain('also converts or merges')->assertFailed();

        $this->assertNothingChanged();
    }

    public function test_loose_pieces_and_packs_can_be_counted_in_their_own_places(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $this->pack->update(['restock_threshold' => 1]);
        $this->pack->storageLocations()->attach($drawer->id, ['quantity' => 0]);
        // Listed in the wrong place: the loose pieces are in the organizer.
        $this->singles->storageLocations()->attach($drawer->id, ['quantity' => 0]);
        $this->singles->update(['restock_threshold' => 10]);
        $checkout = ItemCheckout::factory()->create(['item_id' => $this->singles->id, 'quantity' => 5, 'returned_at' => null, 'storage_location_id' => null]);

        $options = ['--loose-at' => $organizer->id, '--packs-at' => $drawer->id];
        $this->merge($options + ['--dry-run' => true])->expectsOutputToContain('Counted per storage location')->assertSuccessful();
        $this->assertNothingChanged();
        $this->assertFalse($this->singles->fresh()->quantity_split_by_location);

        $this->merge($options)->assertSuccessful();

        $singles = $this->singles->fresh();
        $this->assertTrue($singles->quantity_split_by_location);
        $this->assertSame(672, $singles->quantity_on_hand);
        $this->assertEquals([$organizer->id => 72, $drawer->id => 600], $singles->pivotQuantities());
        // Each place keeps the threshold of the item it came from; item-wide only warns when all are gone.
        $thresholds = $singles->storageLocations->mapWithKeys(fn ($l) => [$l->id => $l->pivot->restock_threshold]);
        $this->assertEquals([$organizer->id => 10, $drawer->id => 100], $thresholds->all());
        $this->assertSame(0, $singles->restock_threshold);
        $this->assertSame($organizer->id, $checkout->fresh()->storage_location_id);
        $this->assertSame(600, (int) StockMovement::where('item_id', $singles->id)->sum('quantity'));
        $this->assertSoftDeleted($this->pack);

        $backup = json_decode(Storage::disk('local')->get(Storage::disk('local')->files('pack-size-transition')[0]), true);
        $this->assertSame([$drawer->id], $backup['merged_into_changes']['previous_storage_location_ids']);
        $this->assertSame([false, true], $backup['merged_into_changes']['quantity_split_by_location']);
        $this->assertSame([10, 0], $backup['merged_into_changes']['restock_threshold']);
    }

    public function test_splitting_drops_other_places_and_adds_no_alert_where_there_was_none(): void
    {
        [$organizer, $drawer, $shelf] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer'), $this->storageLocation('Shelf')];
        $this->singles->storageLocations()->attach($shelf->id, ['quantity' => 0]);

        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => $drawer->id])
            ->expectsOutputToContain('no longer listed at Shelf')->assertSuccessful();

        $singles = $this->singles->fresh();
        $this->assertEquals([$organizer->id => 72, $drawer->id => 600], $singles->pivotQuantities());
        $this->assertNull($singles->restock_threshold);
        $this->assertFalse($singles->isLowStock());
    }

    public function test_splitting_with_no_packs_left_alerts_for_the_pack_place(): void
    {
        Notification::fake();
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $this->pack->update(['quantity_on_hand' => 0, 'restock_threshold' => 0]);
        $this->singles->update(['restock_threshold' => 10]);

        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => $drawer->id])->assertSuccessful();

        $singles = $this->singles->fresh();
        $this->assertEquals([$organizer->id => 72, $drawer->id => 0], $singles->pivotQuantities());
        $this->assertSame([$drawer->id], $singles->lowStockLocations()->pluck('id')->all());
        Notification::assertSentToTimes($this->user, LowStockBatchNotification::class, 1);
    }

    public function test_refuses_places_that_cannot_hold_the_split_stock(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $robot = StorageLocation::create(['location_id' => $this->location->id, 'name' => 'Robot', 'type' => StorageLocation::TYPE_ROBOT]);
        $elsewhere = StorageLocation::create(['location_id' => Location::factory()->create()->id, 'name' => 'Elsewhere', 'type' => 'shelf']);

        $this->merge(['--loose-at' => $drawer->id, '--packs-at' => $drawer->id])->expectsOutputToContain('two different storage locations')->assertFailed();
        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => $robot->id])->expectsOutputToContain('is a robot')->assertFailed();
        $this->merge(['--loose-at' => $elsewhere->id, '--packs-at' => $drawer->id])->expectsOutputToContain('belongs to another location')->assertFailed();
        $this->merge(['--loose-at' => $organizer->id])->expectsOutputToContain('give both')->assertFailed();
        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => 999999])->expectsOutputToContain('not found')->assertFailed();

        $this->singles->update(['quantity_split_by_location' => true]);
        $this->singles->storageLocations()->attach($organizer->id, ['quantity' => 72]);
        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => $drawer->id])->expectsOutputToContain('already keeps stock per storage location')->assertFailed();

        $this->assertNothingChanged();
    }

    public function test_pending_transfers_of_the_singles_item_take_from_the_loose_place(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $pending = $this->transferLine('pending', ['source_item_id' => $this->singles->id, 'transfer_type' => 'permanent', 'quantity' => 20, 'quantity_approved' => null]);
        $done = $this->transferLine('completed', ['source_item_id' => $this->singles->id, 'transfer_type' => 'permanent', 'quantity' => 3]);

        $options = ['--loose-at' => $organizer->id, '--packs-at' => $drawer->id];
        $this->merge($options + ['--dry-run' => true])
            ->expectsOutputToContain("pending transfer(s) #{$pending->transfer_id}. Their 20 will come from Organizer.")->assertSuccessful();
        $this->assertNull($pending->fresh()->source_storage_location_id);

        $this->merge($options)->assertSuccessful();

        $this->assertSame($organizer->id, $pending->fresh()->source_storage_location_id);
        $this->assertNull($done->fresh()->source_storage_location_id);
        app(TransferService::class)->takeOutgoingStock($this->singles->fresh(), $pending->fresh(), 20, 'Transfer');
        $this->assertEquals([$organizer->id => 52, $drawer->id => 600], $this->singles->fresh()->pivotQuantities());
    }

    #[DataProvider('returnRequestedBeforeOrAfterTheSplit')]
    public function test_an_approved_transfer_sent_back_after_the_split_returns_to_the_loose_place(bool $requestedBefore, ?array $stockTaken): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        // Approved while the item had one count: the 20 are already out of its 72.
        $line = $this->transferLine('approved', [
            'source_item_id' => $this->singles->id, 'transfer_type' => 'permanent', 'quantity' => 20, 'quantity_approved' => 20, 'stock_taken' => $stockTaken,
        ]);
        $transfers = app(TransferService::class);
        $return = $requestedBefore ? $transfers->requestReturn($line->transfer, $this->user) : null;

        $options = ['--loose-at' => $organizer->id, '--packs-at' => $drawer->id];
        $this->merge($options + ['--dry-run' => true])
            ->expectsOutputToContain("approved transfer(s) #{$line->transfer_id}. Anything lent or sent back will count at Organizer.")->assertSuccessful();
        $this->merge($options)->assertSuccessful();

        $return ??= $transfers->requestReturn($line->transfer->fresh(), $this->user);
        $transfers->acceptReturn($return->fresh(), $this->user);

        $this->assertEquals([$organizer->id => 92, $drawer->id => 600], $this->singles->fresh()->pivotQuantities());
        $this->assertSame(692, $this->singles->fresh()->quantity_on_hand);
    }

    public static function returnRequestedBeforeOrAfterTheSplit(): array
    {
        $taken = [['storage_location_id' => null, 'quantity' => 20]];

        return [
            'requested after' => [false, $taken],
            'requested before' => [true, $taken],
            'requested after, approved before stock_taken was recorded' => [false, null],
            'requested before, approved before stock_taken was recorded' => [true, null],
        ];
    }

    public function test_an_approved_loan_of_the_singles_item_is_checked_out_from_the_loose_place(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        // Left over from an earlier time the item was split.
        $line = $this->transferLine('approved', [
            'source_item_id' => $this->singles->id, 'transfer_type' => 'loan', 'quantity' => 20, 'quantity_approved' => 20,
            'actual_return_at' => null, 'source_storage_location_id' => $drawer->id,
        ]);

        $this->merge(['--loose-at' => $organizer->id, '--packs-at' => $drawer->id])->assertSuccessful();

        $this->assertSame($organizer->id, app(TransferService::class)->outgoingStorageLocationId($this->singles->fresh(), $line->fresh()));
        $this->assertNull($line->fresh()->stock_taken);
    }

    public function test_places_are_checked_again_when_the_merge_is_applied(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $apply = fn () => app(PackConversionService::class)->applyMerge(
            $this->pack, $this->singles, 100, null, false, $this->user, null, $this->location->id, ['loose' => $organizer, 'packs' => $drawer]
        );

        // Changed by someone else after $drawer was loaded.
        StorageLocation::whereKey($drawer->id)->update(['type' => StorageLocation::TYPE_ROBOT]);
        $result = $apply();
        $this->assertFalse($result['applied']);
        $this->assertStringContainsString('is a robot', implode(' ', $result['plan']['blockers']));

        StorageLocation::whereKey($drawer->id)->delete();
        try {
            $apply();
            $this->fail('A deleted storage location was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer exists', $e->getMessage());
        }
        $this->assertNothingChanged();
    }

    public function test_a_csv_can_name_places_for_some_merges_and_not_others(): void
    {
        [$organizer, $drawer] = [$this->storageLocation('Organizer'), $this->storageLocation('Drawer')];
        $second = $this->item(['name' => 'Washer (20-Pack)', 'quantity_on_hand' => 1]);
        $washer = $this->item(['name' => 'Washer', 'quantity_on_hand' => 3]);
        $header = "item_id,decision,pack_size,merge_into,loose_at,packs_at\n";
        $split = "{$this->pack->id},merge,100,{$this->singles->id},{$organizer->id},{$drawer->id}\n";

        $this->runCsv($header.$split."{$second->id},merge,20,{$this->singles->id},,\n")->expectsOutputToContain('several items merge into')->assertFailed();
        $this->runCsv($header."{$second->id},convert,20,,{$organizer->id},{$drawer->id}\n")->expectsOutputToContain('only when merging')->assertFailed();
        $this->assertNothingChanged();

        $this->runCsv($header.$split."{$second->id},merge,20,{$washer->id},,\n")->assertSuccessful();

        $this->assertEquals([$organizer->id => 72, $drawer->id => 600], $this->singles->fresh()->pivotQuantities());
        $this->assertFalse($washer->fresh()->quantity_split_by_location);
        $this->assertSame(23, $washer->fresh()->quantity_on_hand);
    }

    public function test_singles_that_are_still_low_send_one_combined_alert(): void
    {
        Notification::fake();
        $second = $this->item(['name' => 'Washer (20-Pack)', 'quantity_on_hand' => 1]);
        $washer = $this->item(['name' => 'Washer', 'quantity_on_hand' => 0, 'restock_threshold' => 500]);
        $this->singles->update(['restock_threshold' => 5000]);

        $this->runCsv("item_id,decision,pack_size,merge_into\n{$this->pack->id},merge,100,{$this->singles->id}\n{$second->id},merge,20,{$washer->id}\n")
            ->assertSuccessful();

        Notification::assertSentToTimes($this->user, LowStockBatchNotification::class, 1);
        Notification::assertNotSentTo($this->user, LowStockNotification::class);
    }

    public function test_candidates_report_suggests_the_singles_item(): void
    {
        $this->singles->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 100]);
        $this->item(['name' => 'Endmill (2-Pack)', 'quantity_on_hand' => 4]);
        Location::factory()->create()->items()->create(['name' => 'Endmill', 'quantity_on_hand' => 1]);

        $csv = tempnam(sys_get_temp_dir(), 'candidates');
        $this->artisan('items:pack-candidates', ['--location' => $this->location->id, '--output' => $csv])->assertSuccessful();
        $rows = array_map('str_getcsv', array_filter(explode("\n", file_get_contents($csv))));
        $header = array_shift($rows);
        $rows = collect($rows)->map(fn ($row) => array_combine($header, $row))->keyBy('item_id');
        unlink($csv);

        $this->assertCount(2, $rows);
        $this->assertSame("{$this->singles->id} (72 on hand)", $rows[$this->pack->id]['possible_merge_into']);
        $this->assertSame('', $rows[$this->pack->id]['merge_into']);
        $this->assertSame('', $rows->firstWhere('name', 'Endmill (2-Pack)')['possible_merge_into']);
    }
}
