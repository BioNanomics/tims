<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shopping list lines know their vendor's pack size (#253, part 2).
 * The quantity stays the number of units needed; packs are worked out from it.
 */
class ShoppingListPackSizeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Item $item;

    private Vendor $packVendor;

    private Vendor $singleVendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');

        $this->item = Item::factory()->create(['location_id' => $this->location->id, 'name' => 'M3 Screw']);
        $this->packVendor = Vendor::factory()->global()->create(['name' => 'Pack Vendor']);
        $this->singleVendor = Vendor::factory()->global()->create(['name' => 'Single Vendor']);
        $this->item->vendors()->attach($this->packVendor->id, ['pack_size' => 25]);
        $this->item->vendors()->attach($this->singleVendor->id, ['pack_size' => 1]);
    }

    private function line(array $attributes = []): ShoppingListItem
    {
        return $this->location->shoppingListItems()->create(array_merge([
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'quantity' => 30,
            'vendor_id' => $this->packVendor->id,
            'added_by' => $this->user->id,
        ], $attributes));
    }

    public function test_a_line_works_out_whole_packs_from_its_vendors_pack_size(): void
    {
        $order = $this->line()->packOrder();

        $this->assertSame(25, $order->packSize);
        $this->assertSame(2, $order->packs);
        $this->assertSame(50, $order->unitsOrdered);
        $this->assertSame(20, $order->extraUnits);
    }

    public function test_the_shopping_list_page_gets_each_lines_pack_size(): void
    {
        $this->line();
        $this->line(['vendor_id' => $this->singleVendor->id, 'quantity' => 4]);

        $this->actingAs($this->user)
            ->get(route('locations.shopping-list.index', $this->location))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('shoppingListItems', fn ($lines) => collect($lines)->pluck('pack_size', 'quantity')->all() === [30 => 25, 4 => 1])
            );
    }

    public function test_lines_without_an_item_or_vendor_link_use_a_pack_size_of_one(): void
    {
        $noItem = $this->line(['item_id' => null, 'item_name' => 'Free text part']);
        $noVendor = $this->line(['vendor_id' => null]);
        $unlinkedVendor = $this->line(['vendor_id' => Vendor::factory()->global()->create()->id]);

        $this->assertSame(1, $noItem->packSize());
        $this->assertSame(1, $noVendor->packSize());
        $this->assertSame(1, $unlinkedVendor->packSize());
    }

    public function test_changing_the_lines_vendor_uses_the_new_vendors_pack_size(): void
    {
        $line = $this->line();
        $line->update(['vendor_id' => $this->singleVendor->id]);

        $order = $line->fresh()->packOrder();
        $this->assertSame(30, $order->unitsNeeded);
        $this->assertSame(30, $order->packs);
        $this->assertSame(0, $order->extraUnits);
    }

    public function test_adding_more_of_an_item_adds_units_then_rounds_once(): void
    {
        $line = $this->line(['quantity' => 30]);

        $this->actingAs($this->user)
            ->post(route('locations.items.add-to-shopping-list', [$this->location, $this->item]), ['quantity' => 10])
            ->assertSessionHasNoErrors();

        // 30 + 10 = 40 units needed → 2 packs (50), not 2 packs + 1 pack.
        $line->refresh();
        $this->assertSame(40, $line->quantity);
        $this->assertSame(2, $line->packOrder()->packs);
        $this->assertSame(10, $line->packOrder()->extraUnits);
    }
}
