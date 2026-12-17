<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pack size on the item ↔ vendor link (#253, part 1).
 */
class ItemVendorPackSizeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');
        $this->vendor = Vendor::factory()->global()->create(['name' => 'Screw Shop']);
    }

    private function itemPayload(array $vendorRow): array
    {
        return [
            'name' => 'M3 Screw',
            'quantity_on_hand' => 0,
            'consumable' => true,
            'vendors' => [array_merge(['vendor_id' => $this->vendor->id], $vendorRow)],
        ];
    }

    public function test_existing_vendor_links_default_to_a_pack_size_of_one(): void
    {
        $item = Item::factory()->create(['location_id' => $this->location->id]);
        $item->vendors()->attach($this->vendor->id, ['item_number' => 'OLD-1']);

        $this->assertSame(1, (int) $item->vendors()->first()->pivot->pack_size);
    }

    public function test_creating_an_item_saves_the_vendor_pack_size(): void
    {
        $this->actingAs($this->user)
            ->post(route('locations.items.store', $this->location), $this->itemPayload(['pack_size' => 25]))
            ->assertSessionHasNoErrors();

        $item = Item::where('name', 'M3 Screw')->firstOrFail();
        $this->assertSame(25, (int) $item->vendors()->first()->pivot->pack_size);
    }

    public function test_a_blank_or_missing_pack_size_is_saved_as_one(): void
    {
        $this->actingAs($this->user)
            ->post(route('locations.items.store', $this->location), $this->itemPayload(['pack_size' => '']))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->user)
            ->post(route('locations.items.store', $this->location), array_merge(
                $this->itemPayload([]),
                ['name' => 'M4 Screw'],
            ))
            ->assertSessionHasNoErrors();

        foreach (['M3 Screw', 'M4 Screw'] as $name) {
            $item = Item::where('name', $name)->firstOrFail();
            $this->assertSame(1, (int) $item->vendors()->first()->pivot->pack_size, $name);
        }
    }

    public function test_pack_size_must_be_a_whole_number_of_at_least_one(): void
    {
        foreach ([0, -5, 2.5, 'abc'] as $bad) {
            $this->actingAs($this->user)
                ->post(route('locations.items.store', $this->location), $this->itemPayload(['pack_size' => $bad]))
                ->assertSessionHasErrors('vendors.0.pack_size');
        }

        $this->assertSame(0, Item::where('name', 'M3 Screw')->count());
    }

    public function test_updating_the_pack_size_saves_it_and_logs_the_change(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Zip Tie',
            'quantity_on_hand' => 0,
        ]);
        $item->vendors()->attach($this->vendor->id, ['pack_size' => 1]);

        // No stock and no threshold, so saving a pack size doesn't stop to ask about units.
        $this->actingAs($this->user)
            ->patch(route('locations.items.update', [$this->location, $item]), [
                'name' => 'Zip Tie',
                'quantity_on_hand' => 0,
                'restock_threshold' => null,
                'consumable' => true,
                'vendors' => [['vendor_id' => $this->vendor->id, 'pack_size' => 100]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(100, (int) $item->vendors()->first()->pivot->pack_size);

        $history = ItemHistory::where('item_id', $item->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString("Vendor 'Screw Shop': Pack size: 1 → 100", (string) $history->notes);
    }

    public function test_updating_without_changing_the_pack_size_does_not_log_it(): void
    {
        $item = Item::factory()->create([
            'location_id' => $this->location->id,
            'name' => 'Zip Tie',
            'quantity_on_hand' => 0,
        ]);
        $item->vendors()->attach($this->vendor->id, ['pack_size' => 100]);

        $this->actingAs($this->user)
            ->patch(route('locations.items.update', [$this->location, $item]), [
                'name' => 'Zip Tie',
                'quantity_on_hand' => 0,
                'consumable' => true,
                'vendors' => [['vendor_id' => $this->vendor->id, 'pack_size' => '100']],
            ])
            ->assertSessionHasNoErrors();

        $notes = ItemHistory::where('item_id', $item->id)->pluck('notes')->implode(' | ');
        $this->assertStringNotContainsString('Pack size', $notes);
    }

    public function test_clone_search_carries_the_pack_size_of_each_vendor(): void
    {
        $partner = Location::factory()->create();
        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $this->location->id,
            'requested_location_id' => $partner->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $source = Item::factory()->create(['location_id' => $partner->id, 'name' => 'Partner Screw QQ']);
        $source->vendors()->attach($this->vendor->id, ['pack_size' => 25, 'preference' => 'preferred']);

        $this->actingAs($this->user)
            ->getJson(route('locations.items.clone-search', $this->location).'?q=QQ')
            ->assertOk()
            ->assertJsonPath('items.0.vendor_associations.0.pack_size', 25);
    }
}
