<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #320: unsplit items tagged with a bin and its parents (left by the old item form,
 * which ticked every parent of a picked bin) must not lose their stock on save.
 */
class CascadedStorageLocationTagsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $location;

    private StorageLocation $cage;

    private StorageLocation $toolbox;

    private StorageLocation $bin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->location = Location::factory()->create(['storage_location_mode' => 'hierarchy']);
        $this->location->addUser($this->admin, 'admin');

        $this->cage = $this->location->storageLocations()->create(['name' => 'Inventory Cage', 'sort_order' => 0]);
        $this->toolbox = $this->location->storageLocations()->create(['name' => 'White Toolbox', 'parent_id' => $this->cage->id, 'sort_order' => 0]);
        $this->bin = $this->location->storageLocations()->create(['name' => 'B3', 'parent_id' => $this->toolbox->id, 'sort_order' => 0]);
    }

    /** An unsplit item with stock, tagged at a bin and both of its parents (pivot quantities 0). */
    private function cascadedItem(int $quantity = 8, string $name = 'Standoff'): Item
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => $name,
            'quantity_on_hand' => $quantity,
            'quantity_split_by_location' => false,
        ]);
        $item->storageLocations()->attach([$this->cage->id, $this->toolbox->id, $this->bin->id]);

        return $item;
    }

    private function updatePayload(Item $item, array $overrides): array
    {
        return array_merge([
            'name' => $item->name,
            'quantity_on_hand' => $item->quantity_on_hand,
            'consumable' => false,
            'category_ids' => [],
            'custom_field_values' => [],
            'vendors' => [],
        ], $overrides);
    }

    public function test_saving_only_the_bin_keeps_the_quantity(): void
    {
        $item = $this->cascadedItem();

        $this->actingAs($this->admin)
            ->patch(route('locations.items.update', [$this->location, $item]), $this->updatePayload($item, [
                'storage_location_ids' => [$this->bin->id],
            ]))
            ->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertSame(8, $item->quantity_on_hand);
        $this->assertFalse($item->quantity_split_by_location);
        $this->assertSame([$this->bin->id], $item->storageLocations()->pluck('storage_locations.id')->all());
    }

    public function test_saving_all_tags_with_zero_per_location_quantities_is_refused(): void
    {
        $item = $this->cascadedItem();

        // What the old edit form submitted: the total recomputed from the all-zero pivots.
        $this->actingAs($this->admin)
            ->patch(route('locations.items.update', [$this->location, $item]), $this->updatePayload($item, [
                'quantity_on_hand' => 0,
                'storage_location_ids' => [$this->cage->id, $this->toolbox->id, $this->bin->id],
                'storage_location_quantities' => [$this->cage->id => 0, $this->toolbox->id => 0, $this->bin->id => 0],
            ]))
            ->assertSessionHasErrors('storage_location_quantities');

        $item->refresh();
        $this->assertSame(8, $item->quantity_on_hand);
        $this->assertFalse($item->quantity_split_by_location);
    }

    public function test_saving_all_tags_with_the_stock_seeded_into_the_bin_splits_it(): void
    {
        $item = $this->cascadedItem();

        // What the fixed edit form submits: the existing stock seeded into the bin.
        $this->actingAs($this->admin)
            ->patch(route('locations.items.update', [$this->location, $item]), $this->updatePayload($item, [
                'quantity_on_hand' => 8,
                'storage_location_ids' => [$this->cage->id, $this->toolbox->id, $this->bin->id],
                'storage_location_quantities' => [$this->cage->id => 0, $this->toolbox->id => 0, $this->bin->id => 8],
            ]))
            ->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertSame(8, $item->quantity_on_hand);
        $this->assertTrue($item->quantity_split_by_location);
        $this->assertSame(8, $item->quantityAt($this->bin));
    }

    public function test_an_unsplit_item_with_no_stock_can_still_be_split_with_zeros(): void
    {
        $item = $this->cascadedItem(0);

        $this->actingAs($this->admin)
            ->patch(route('locations.items.update', [$this->location, $item]), $this->updatePayload($item, [
                'storage_location_ids' => [$this->toolbox->id, $this->bin->id],
                'storage_location_quantities' => [$this->toolbox->id => 0, $this->bin->id => 0],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($item->refresh()->quantity_split_by_location);
    }

    public function test_repair_dry_run_changes_nothing(): void
    {
        $item = $this->cascadedItem();

        $this->artisan('items:remove-cascaded-storage-tags')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('Would fix 1 item(s)')
            ->assertSuccessful();

        $this->assertSame(3, $item->storageLocations()->count());
    }

    public function test_repair_removes_parent_tags_and_keeps_stock_and_filters(): void
    {
        $item = $this->cascadedItem();
        $untouched = Item::factory()->create(['location_id' => $this->location->id, 'quantity_on_hand' => 3]);
        $untouched->storageLocations()->attach($this->bin->id);

        $this->artisan('items:remove-cascaded-storage-tags', ['--apply' => true])
            ->expectsOutputToContain('Fixed 1 item(s); 0 need manual review')
            ->assertSuccessful();

        $item->refresh();
        $this->assertSame(8, $item->quantity_on_hand);
        $this->assertFalse($item->quantity_split_by_location);
        $this->assertSame([$this->bin->id], $item->storageLocations()->pluck('storage_locations.id')->all());
        $this->assertTrue(ItemHistory::where('item_id', $item->id)->where('notes', 'like', 'Removed parent storage location tags%')->exists());

        // Filtering by each ancestor still finds the item through its bin.
        foreach ([$this->cage, $this->toolbox, $this->bin] as $storageLocation) {
            $this->actingAs($this->admin)
                ->get(route('locations.items.index', [$this->location, 'storage_location_ids' => [$storageLocation->id], 'hide_no_available' => 0]))
                ->assertInertia(fn ($page) => $page->where('filteredCount', 2));
        }
    }

    public function test_repair_leaves_unrelated_multi_tag_items_for_review(): void
    {
        $other = $this->location->storageLocations()->create(['name' => 'Slatwall', 'sort_order' => 1]);
        $item = Item::factory()->create(['location_id' => $this->location->id, 'quantity_on_hand' => 4]);
        $item->storageLocations()->attach([$this->bin->id, $other->id]);

        $this->artisan('items:remove-cascaded-storage-tags', ['--apply' => true])
            ->expectsOutputToContain('Fixed 0 item(s); 1 need manual review')
            ->assertSuccessful();

        $this->assertSame(2, $item->storageLocations()->count());
    }

    public function test_repair_skips_split_items(): void
    {
        $item = Item::factory()->create(['location_id' => $this->location->id, 'quantity_on_hand' => 5, 'quantity_split_by_location' => true]);
        $item->storageLocations()->attach([$this->toolbox->id => ['quantity' => 2], $this->bin->id => ['quantity' => 3]]);

        $this->artisan('items:remove-cascaded-storage-tags', ['--apply' => true])->assertSuccessful();

        $this->assertSame(2, $item->storageLocations()->count());
    }

    public function test_filtering_by_any_ancestor_finds_an_item_tagged_only_on_a_grandchild_bin(): void
    {
        $item = Item::factory()->create(['location_id' => $this->location->id, 'name' => 'Grandchild Only', 'quantity_on_hand' => 2]);
        $item->storageLocations()->attach($this->bin->id);

        foreach ([$this->cage, $this->toolbox, $this->bin] as $storageLocation) {
            $query = ['storage_location_ids' => [$storageLocation->id], 'hide_no_available' => 0];

            $this->actingAs($this->admin)
                ->get(route('locations.items.index', [$this->location, ...$query]))
                ->assertInertia(fn ($page) => $page->where('filteredCount', 1));

            $this->actingAs($this->admin)
                ->get(route('locations.items.inventory.index', [$this->location, ...$query]))
                ->assertInertia(fn ($page) => $page->where('filteredCount', 1));

            $csv = $this->actingAs($this->admin)
                ->get(route('locations.items.export', [$this->location, ...$query]))
                ->assertOk()
                ->streamedContent();
            $this->assertStringContainsString('Grandchild Only', $csv);
        }
    }

    public function test_trusted_inventory_filter_by_ancestor_finds_a_grandchild_bin_item(): void
    {
        $item = Item::factory()->create(['location_id' => $this->location->id, 'name' => 'Grandchild Only', 'quantity_on_hand' => 2]);
        $item->storageLocations()->attach($this->bin->id);

        $partnerAdmin = User::factory()->create();
        $partner = Location::factory()->create();
        $partner->addUser($partnerAdmin, 'admin');
        TrustRelationship::create([
            'requester_location_id' => $partner->id,
            'requested_location_id' => $this->location->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requested_allow_inventory_browsing' => true,
        ]);

        $this->actingAs($partnerAdmin)
            ->get(route('trusted-inventory.index', [$this->location, 'storage_location_ids' => [$this->cage->id]]))
            ->assertInertia(fn ($page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.id', $item->id));
    }
}
