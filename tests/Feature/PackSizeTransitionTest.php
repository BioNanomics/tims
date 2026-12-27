<?php

namespace Tests\Feature;

use App\Console\Commands\ListPackCandidates;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PackConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Converting items that were counted in packs to single units (pack size transition, #253):
 * items:convert-to-units, items:pack-candidates and PackConversionService.
 */
class PackSizeTransitionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');
        $this->vendor = Vendor::factory()->create(['location_id' => $this->location->id]);
    }

    /** "Zip ties 100pk": 3 packs on hand at $5.00 a pack, restock at 1 pack. */
    private function packItem(array $attributes = []): Item
    {
        $item = $this->location->items()->create(array_merge([
            'name' => 'Zip ties 100pk',
            'quantity_on_hand' => 3,
            'restock_threshold' => 1,
            'consumable' => true,
            'cost' => 5.00,
            'price' => 5.00,
        ], $attributes));
        $item->vendors()->attach($this->vendor->id, ['vendor_sku' => 'ZT-100']);

        return $item;
    }

    private function openOrderLine(Item $item, array $attributes = [], string $status = PurchaseOrder::STATUS_ORDERED): PurchaseOrderItem
    {
        $order = PurchaseOrder::factory()->create([
            'location_id' => $this->location->id,
            'vendor_id' => $this->vendor->id,
            'status' => $status,
            'ordered_by' => $this->user->id,
        ]);

        return PurchaseOrderItem::factory()->create(array_merge([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity_ordered' => 4,
            'quantity_received' => 1,
            'pack_size' => 1,
            'packs_ordered' => 4,
            'unit_cost' => 5.00,
        ], $attributes));
    }

    public function test_converts_stock_thresholds_prices_vendor_pack_size_and_open_lines_together(): void
    {
        $item = $this->packItem();
        $listLine = ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'vendor_id' => $this->vendor->id,
            'quantity' => 2,
            'added_by' => $this->user->id,
        ]);
        $orderLine = $this->openOrderLine($item);
        $receivedLine = $this->openOrderLine($item, ['quantity_ordered' => 2, 'quantity_received' => 2, 'packs_ordered' => 2], PurchaseOrder::STATUS_RECEIVED);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true, '--user-id' => $this->user->id])
            ->assertSuccessful();

        $item->refresh();
        $this->assertSame(300, $item->quantity_on_hand);
        $this->assertSame(100, $item->restock_threshold);
        $this->assertEquals('0.0500', $item->cost);
        $this->assertEquals('0.0500', $item->price);
        $this->assertSame(100, (int) $item->vendors()->first()->pivot->pack_size);

        // The shopping list now asks for units: 200 units = the same 2 packs from this vendor.
        $listLine->refresh();
        $this->assertSame(200, $listLine->quantity);
        $this->assertSame(2, $listLine->packOrder()->packs);

        // An open order line keeps what was ordered, now as packs of 100.
        $orderLine->refresh();
        $this->assertSame(400, $orderLine->quantity_ordered);
        $this->assertSame(100, $orderLine->quantity_received);
        $this->assertSame(4, $orderLine->packs_ordered);
        $this->assertSame(100, $orderLine->pack_size);
        $this->assertEquals('0.0500', $orderLine->unit_cost);

        // Received orders are history and stay as they were.
        $receivedLine->refresh();
        $this->assertSame(2, $receivedLine->quantity_ordered);
        $this->assertSame(1, $receivedLine->pack_size);

        // A change of unit, not a stock change: no movement, one history entry.
        $this->assertSame(0, StockMovement::where('item_id', $item->id)->count());
        $history = ItemHistory::where('item_id', $item->id)->where('event_type', PackConversionService::HISTORY_EVENT)->sole();
        $this->assertSame($this->user->id, $history->user_id);
        $this->assertSame(100, $history->metadata['pack_size']);
        $this->assertSame(3, $history->metadata['before']['quantity_on_hand']);

        $backups = Storage::disk('local')->files('pack-size-transition');
        $this->assertCount(1, $backups);
        $this->assertStringContainsString('"pack_size":100', Storage::disk('local')->get($backups[0]));
    }

    public function test_converts_per_storage_location_stock_and_keeps_the_sum_invariant(): void
    {
        $item = $this->packItem(['quantity_on_hand' => 5, 'quantity_split_by_location' => true]);
        $cage = $this->location->storageLocations()->create(['name' => 'Cage', 'sort_order' => 0]);
        $bin = $this->location->storageLocations()->create(['name' => 'Bin', 'sort_order' => 1]);
        $item->storageLocations()->attach($cage->id, ['quantity' => 3, 'restock_threshold' => 1]);
        $item->storageLocations()->attach($bin->id, ['quantity' => 2, 'restock_threshold' => null]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->assertSuccessful();

        $item->refresh();
        $pivots = DB::table('item_storage_location')->where('item_id', $item->id)->pluck('quantity', 'storage_location_id');
        $this->assertSame(300, (int) $pivots[$cage->id]);
        $this->assertSame(200, (int) $pivots[$bin->id]);
        $this->assertSame($item->quantity_on_hand, (int) $pivots->sum());
        $this->assertSame(100, (int) DB::table('item_storage_location')->where('item_id', $item->id)->where('storage_location_id', $cage->id)->value('restock_threshold'));
        $this->assertNull(DB::table('item_storage_location')->where('item_id', $item->id)->where('storage_location_id', $bin->id)->value('restock_threshold'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $item = $this->packItem();

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--dry-run' => true])
            ->expectsOutputToContain('1 ready, 0 blocked.')
            ->assertSuccessful();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
        $this->assertSame(1, (int) $item->vendors()->first()->pivot->pack_size);
        $this->assertSame(0, ItemHistory::where('event_type', PackConversionService::HISTORY_EVENT)->count());
    }

    public function test_refuses_an_item_with_an_open_checkout(): void
    {
        $item = $this->packItem();
        ItemCheckout::factory()->create(['item_id' => $item->id, 'user_id' => $this->user->id, 'quantity' => 1]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain('open checkout')
            ->assertFailed();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
    }

    public function test_refuses_an_item_on_an_open_transfer(): void
    {
        $item = $this->packItem();
        $transfer = Transfer::factory()->create([
            'source_location_id' => $this->location->id,
            'status' => 'approved',
        ]);
        TransferItem::factory()->create(['transfer_id' => $transfer->id, 'source_item_id' => $item->id, 'quantity' => 1]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain("open transfer(s) #{$transfer->id}")
            ->assertFailed();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
    }

    public function test_refuses_an_item_that_already_has_a_pack_size(): void
    {
        $item = $this->packItem();
        $item->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 25]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 25, '--force' => true])
            ->expectsOutputToContain('Already has a pack size')
            ->assertFailed();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
    }

    public function test_sub_cent_unit_prices_convert_exactly(): void
    {
        // The REFINERY cases from #358: $5.50 and $20.23 per 100.
        $item = $this->packItem(['cost' => 5.50, 'price' => 20.23]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain('5.50 → 0.055')
            ->assertSuccessful();

        $this->assertSame('0.0550', $item->fresh()->cost);
        $this->assertSame('0.2023', $item->fresh()->price);
    }

    public function test_allows_drift_too_small_to_change_what_a_pack_adds_up_to(): void
    {
        // $8.99 / 12 = $0.74917 → $0.7492, so a pack adds up to $8.9904: still $8.99.
        $item = $this->packItem(['cost' => 8.99, 'price' => 8.99]);

        $plan = app(PackConversionService::class)->plan($item, 12);

        $this->assertSame([], $plan['blockers']);
        $this->assertSame([], $plan['warnings']);
        $this->assertSame(['8.99', '0.7492'], $plan['changes']['cost']);
    }

    public function test_refuses_prices_that_change_a_packs_total_unless_rounding_is_allowed(): void
    {
        // $8.99 / 1000 = $0.00899 → $0.009, so a pack would add up to $9.00.
        $item = $this->packItem(['cost' => 8.99, 'price' => 8.99]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 1000, '--force' => true])
            ->expectsOutputToContain('$8.99 per pack becomes $0.009 per unit, so a pack of 1000 adds up to $9.00 (+$0.01)')
            ->assertFailed();
        $this->assertSame(3, $item->fresh()->quantity_on_hand);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 1000, '--force' => true, '--allow-rounding' => true])
            ->assertSuccessful();
        $this->assertSame('0.0090', $item->fresh()->cost);
        $this->assertSame(3000, $item->fresh()->quantity_on_hand);
    }

    public function test_only_sets_the_pack_size_on_the_vendors_given(): void
    {
        $item = $this->packItem();
        $singles = Vendor::factory()->create(['location_id' => $this->location->id]);
        $item->vendors()->attach($singles->id);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--vendor' => [$this->vendor->id], '--force' => true])
            ->assertSuccessful();

        $packSizes = DB::table('item_vendor')->where('item_id', $item->id)->pluck('pack_size', 'vendor_id');
        $this->assertSame(100, (int) $packSizes[$this->vendor->id]);
        $this->assertSame(1, (int) $packSizes[$singles->id]);
    }

    public function test_open_order_lines_from_a_vendor_left_out_stay_in_singles(): void
    {
        $item = $this->packItem();
        $singles = Vendor::factory()->create(['location_id' => $this->location->id]);
        $item->vendors()->attach($singles->id);
        $packLine = $this->openOrderLine($item);
        $singlesLine = $this->openOrderLine($item);
        $singlesLine->purchaseOrder->update(['vendor_id' => $singles->id]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--vendor' => [$this->vendor->id], '--force' => true])
            ->assertSuccessful();

        $packLine->refresh();
        $this->assertSame([400, 4, 100], [$packLine->quantity_ordered, $packLine->packs_ordered, $packLine->pack_size]);
        $singlesLine->refresh();
        $this->assertSame([400, 400, 1], [$singlesLine->quantity_ordered, $singlesLine->packs_ordered, $singlesLine->pack_size]);
        $this->assertSame(100, $singlesLine->quantity_received);
        $this->assertEquals('0.0500', $singlesLine->unit_cost);
    }

    public function test_reads_a_csv_saved_by_excel_as_utf8(): void
    {
        $item = $this->packItem();
        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, "\xEF\xBB\xBFitem_id,decision,pack_size\r\n{$item->id},convert,100\r\n");

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true])->assertSuccessful();

        $this->assertSame(300, $item->fresh()->quantity_on_hand);
        unlink($csv);
    }

    public function test_converts_the_rows_marked_convert_in_a_candidates_csv(): void
    {
        $convert = $this->packItem();
        $leave = $this->packItem(['name' => 'Battery (1)']);

        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, "item_id,name,decision,pack_size\n{$convert->id},Zip ties,convert,100\n{$leave->id},Battery,leave,\n");

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true])->assertSuccessful();

        $this->assertSame(300, $convert->fresh()->quantity_on_hand);
        $this->assertSame(3, $leave->fresh()->quantity_on_hand);
        unlink($csv);
    }

    public function test_csv_row_marked_convert_without_a_pack_size_stops_before_changing_anything(): void
    {
        $item = $this->packItem();
        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, "item_id,decision,pack_size\n{$item->id},convert,\n");

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true])->assertFailed();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
        unlink($csv);
    }

    public function test_running_again_does_not_convert_an_item_without_a_vendor_twice(): void
    {
        $item = $this->location->items()->create(['name' => 'Zip ties 100pk', 'quantity_on_hand' => 3, 'consumable' => true]);
        $arguments = ['--location' => $this->location->id, 'items' => [$item->id], '--pack-size' => 100, '--force' => true];

        $this->artisan('items:convert-to-units', $arguments)->assertSuccessful();
        $this->assertSame(300, $item->fresh()->quantity_on_hand);

        $this->artisan('items:convert-to-units', $arguments)
            ->expectsOutputToContain('Already converted to single units')
            ->assertFailed();
        $this->assertSame(300, $item->fresh()->quantity_on_hand);
    }

    public function test_csv_row_without_its_trailing_empty_columns_is_still_converted(): void
    {
        $item = $this->packItem();
        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, "item_id,decision,pack_size,notes\n\n{$item->id},convert,100\n");

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true])->assertSuccessful();

        $this->assertSame(300, $item->fresh()->quantity_on_hand);
        unlink($csv);
    }

    public function test_csv_row_with_extra_columns_stops_before_changing_anything(): void
    {
        $item = $this->packItem();
        $csv = tempnam(sys_get_temp_dir(), 'packs');
        file_put_contents($csv, "item_id,decision,pack_size\n{$item->id},convert,100,oops\n");

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, '--from-csv' => $csv, '--force' => true])
            ->expectsOutputToContain('Line 2: has more columns than the header')
            ->assertFailed();

        $this->assertSame(3, $item->fresh()->quantity_on_hand);
        unlink($csv);
    }

    private function updateItem(Item $item, int $packSize, array $extra = [])
    {
        return $this->actingAs($this->user)->patch(route('locations.items.update', [$this->location, $item]), array_merge([
            'name' => $item->name,
            'quantity_on_hand' => $item->quantity_on_hand,
            'consumable' => true,
            'vendors' => [['vendor_id' => $this->vendor->id, 'pack_size' => $packSize]],
        ], $extra));
    }

    public function test_setting_a_pack_size_on_an_item_with_stock_asks_whether_the_stock_is_single_units(): void
    {
        $item = $this->packItem();

        $this->updateItem($item, 100)->assertSessionHasErrors('pack_size_units_confirmed');
        $this->assertSame(1, (int) $item->vendors()->first()->pivot->pack_size);
        $this->assertSame(3, $item->fresh()->quantity_on_hand);

        $this->updateItem($item, 100, ['pack_size_units_confirmed' => true])->assertSessionHasNoErrors();
        $this->assertSame(100, (int) $item->vendors()->first()->pivot->pack_size);
        // Confirmed as single units, so the count is left alone.
        $this->assertSame(3, $item->fresh()->quantity_on_hand);
    }

    public function test_confirmation_asks_about_the_count_being_saved(): void
    {
        $item = $this->packItem();

        $response = $this->updateItem($item, 100, ['quantity_on_hand' => 300]);
        $response->assertSessionHasErrors('pack_size_units_confirmed');
        $message = session('errors')->first('pack_size_units_confirmed');
        $this->assertStringContainsString('with 300 on hand', $message);
        $this->assertStringContainsString('If 300 is single units', $message);

        // Emptying the item and clearing its threshold leaves no count to ask about.
        $this->updateItem($item, 100, ['quantity_on_hand' => 0, 'restock_threshold' => null])->assertSessionHasNoErrors();
    }

    public function test_no_confirmation_needed_without_any_counts_or_when_the_pack_size_was_already_set(): void
    {
        $empty = $this->packItem(['name' => 'Empty 100pk', 'quantity_on_hand' => 0, 'restock_threshold' => null]);
        $this->updateItem($empty, 100)->assertSessionHasNoErrors();

        $packed = $this->packItem(['name' => 'Packed 100pk']);
        $packed->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 100]);
        $this->updateItem($packed, 50)->assertSessionHasNoErrors();
        $this->assertSame(50, (int) $packed->vendors()->first()->pivot->pack_size);

        $singles = $this->packItem(['name' => 'Singles']);
        $this->updateItem($singles, 1)->assertSessionHasNoErrors();
    }

    public function test_empty_item_with_a_shopping_list_line_still_asks(): void
    {
        // 0 on hand, but the list asks for 2 bags: a pack size of 100 would order 2 zip ties.
        $item = $this->packItem(['quantity_on_hand' => 0, 'restock_threshold' => null]);
        ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'vendor_id' => $this->vendor->id,
            'quantity' => 2,
            'added_by' => $this->user->id,
        ]);

        $this->updateItem($item, 100)->assertSessionHasErrors('pack_size_units_confirmed');
        $this->assertSame(1, (int) $item->vendors()->first()->pivot->pack_size);
    }

    public function test_empty_item_with_a_restock_threshold_or_open_order_line_still_asks(): void
    {
        $withThreshold = $this->packItem(['name' => 'Rivets 50pk', 'quantity_on_hand' => 0, 'restock_threshold' => 2]);
        $this->updateItem($withThreshold, 50)->assertSessionHasErrors('pack_size_units_confirmed');

        $onOrder = $this->packItem(['name' => 'Inserts 10pk', 'quantity_on_hand' => 0, 'restock_threshold' => null]);
        $this->openOrderLine($onOrder, ['quantity_received' => 0]);
        $this->updateItem($onOrder, 10)->assertSessionHasErrors('pack_size_units_confirmed');
    }

    public function test_restocking_an_empty_item_and_setting_a_pack_size_in_one_save_asks(): void
    {
        $item = $this->packItem(['quantity_on_hand' => 0, 'restock_threshold' => null]);
        $item->quantity_on_hand = 4;

        $this->updateItem($item, 100)->assertSessionHasErrors('pack_size_units_confirmed');
        $this->assertStringContainsString("You're saving this item with 4 on hand.", session('errors')->first('pack_size_units_confirmed'));
        $this->assertSame(0, $item->fresh()->quantity_on_hand);
    }

    public function test_candidates_report_lists_pack_like_names_with_open_lines(): void
    {
        $zipTies = $this->packItem();
        $this->location->items()->create(['name' => 'Falcon 500', 'quantity_on_hand' => 2, 'consumable' => false]);
        $alreadyPacked = $this->packItem(['name' => 'Rivets 50pk']);
        $alreadyPacked->vendors()->updateExistingPivot($this->vendor->id, ['pack_size' => 50]);
        $this->openOrderLine($zipTies);

        $csv = tempnam(sys_get_temp_dir(), 'candidates');
        $this->artisan('items:pack-candidates', ['--output' => $csv])->assertSuccessful();

        $rows = array_map('str_getcsv', array_filter(explode("\n", file_get_contents($csv))));
        $header = array_shift($rows);
        $rows = array_map(fn ($row) => array_combine($header, $row), $rows);

        $this->assertCount(1, $rows);
        $this->assertSame((string) $zipTies->id, $rows[0]['item_id']);
        $this->assertSame('100', $rows[0]['guessed_pack_size']);
        $this->assertSame('1', $rows[0]['open_po_lines']);
        $this->assertSame('', $rows[0]['decision']);
        unlink($csv);
    }

    public function test_refuses_items_from_any_other_location(): void
    {
        $ours = $this->packItem();
        $team = Location::factory()->create(['name' => 'Team 1234']);
        $theirs = $team->items()->create(['name' => 'Zip ties 100pk', 'quantity_on_hand' => 3, 'consumable' => true]);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->id, 'items' => [$ours->id, $theirs->id], '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain("Belongs to location #{$team->id}")
            ->assertFailed();

        // The item at the chosen location is still converted; the other location's is not.
        $this->assertSame(300, $ours->fresh()->quantity_on_hand);
        $this->assertSame(3, $theirs->fresh()->quantity_on_hand);
    }

    public function test_location_is_required_and_can_be_given_by_name(): void
    {
        $item = $this->packItem();

        $this->artisan('items:convert-to-units', ['items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->expectsOutputToContain('--location is required')
            ->assertFailed();
        $this->assertSame(3, $item->fresh()->quantity_on_hand);

        $this->artisan('items:convert-to-units', ['--location' => $this->location->name, 'items' => [$item->id], '--pack-size' => 100, '--force' => true])
            ->assertSuccessful();
        $this->assertSame(300, $item->fresh()->quantity_on_hand);
    }

    public function test_candidates_report_can_be_limited_to_one_location(): void
    {
        $ours = $this->packItem();
        $team = Location::factory()->create();
        $team->items()->create(['name' => 'Rivets 50pk', 'quantity_on_hand' => 2, 'consumable' => true]);

        $csv = tempnam(sys_get_temp_dir(), 'candidates');
        $this->artisan('items:pack-candidates', ['--location' => $this->location->id, '--output' => $csv])->assertSuccessful();

        $lines = array_values(array_filter(explode("\n", file_get_contents($csv))));
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith("{$ours->id},", $lines[1]);
        unlink($csv);
    }

    public function test_candidates_report_lists_every_item_when_there_are_more_than_one_chunk(): void
    {
        // Names in the opposite order to the IDs, so paging by one while sorting by the other shows.
        $rows = [];
        for ($i = 1; $i <= 600; $i++) {
            $rows[] = [
                'location_id' => $this->location->id,
                'name' => sprintf('Part %03d 10pk', 601 - $i),
                'quantity_on_hand' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('items')->insert($chunk);
        }

        $csv = tempnam(sys_get_temp_dir(), 'candidates');
        $this->artisan('items:pack-candidates', ['--location' => $this->location->id, '--output' => $csv])->assertSuccessful();

        $lines = array_values(array_filter(explode("\n", file_get_contents($csv))));
        $this->assertCount(601, $lines);
        $this->assertStringContainsString('Part 001 10pk', $lines[1]);
        $this->assertStringContainsString('Part 600 10pk', $lines[600]);
        unlink($csv);
    }

    public function test_pack_size_guess_from_names(): void
    {
        $command = new ListPackCandidates;

        $this->assertSame(100, $command->guessPackSize('Zip ties 100pk'));
        $this->assertSame(25, $command->guessPackSize('#10-32 SHCS 25 pack'));
        $this->assertSame(50, $command->guessPackSize('Bag of 50 rivets'));
        $this->assertSame(12, $command->guessPackSize('Pop rivets (12)'));
        $this->assertSame(10, $command->guessPackSize('Heat-set inserts 10 pcs'));
        $this->assertNull($command->guessPackSize('Falcon 500'));
        $this->assertNull($command->guessPackSize('Battery (1)'));
        $this->assertNull($command->guessPackSize('4x4 gusset'));
    }
}
