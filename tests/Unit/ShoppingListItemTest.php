<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShoppingListItemTest extends TestCase
{
    use RefreshDatabase;

    // ========== Relationship Tests ==========

    public function test_belongs_to_location(): void
    {
        $location = Location::factory()->create();
        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertInstanceOf(Location::class, $shoppingListItem->location);
        $this->assertEquals($location->id, $shoppingListItem->location->id);
    }

    public function test_belongs_to_item_when_linked(): void
    {
        $item = Item::factory()->create();
        $shoppingListItem = ShoppingListItem::factory()->create([
            'item_id' => $item->id,
            'location_id' => $item->location_id,
        ]);

        $this->assertInstanceOf(Item::class, $shoppingListItem->item);
        $this->assertEquals($item->id, $shoppingListItem->item->id);
    }

    public function test_item_relationship_is_null_for_free_text_items(): void
    {
        $shoppingListItem = ShoppingListItem::factory()->create([
            'item_id' => null,
        ]);

        $this->assertNull($shoppingListItem->item);
    }

    public function test_belongs_to_vendor_when_set(): void
    {
        $vendor = Vendor::factory()->create();
        $shoppingListItem = ShoppingListItem::factory()->create([
            'vendor_id' => $vendor->id,
            'location_id' => $vendor->location_id,
        ]);

        $this->assertInstanceOf(Vendor::class, $shoppingListItem->vendor);
        $this->assertEquals($vendor->id, $shoppingListItem->vendor->id);
    }

    public function test_vendor_relationship_is_null_when_not_set(): void
    {
        $shoppingListItem = ShoppingListItem::factory()->create([
            'vendor_id' => null,
        ]);

        $this->assertNull($shoppingListItem->vendor);
    }

    public function test_belongs_to_added_by_user(): void
    {
        $user = User::factory()->create();
        $shoppingListItem = ShoppingListItem::factory()->create([
            'added_by' => $user->id,
        ]);

        $this->assertInstanceOf(User::class, $shoppingListItem->addedBy);
        $this->assertEquals($user->id, $shoppingListItem->addedBy->id);
    }

    // ========== Attribute Casting Tests ==========

    public function test_quantity_is_cast_to_integer(): void
    {
        $shoppingListItem = ShoppingListItem::factory()->create([
            'quantity' => '5',
        ]);

        $this->assertIsInt($shoppingListItem->quantity);
        $this->assertEquals(5, $shoppingListItem->quantity);
    }

    public function test_needed_by_is_cast_to_date(): void
    {
        $date = now()->addDays(7);
        $shoppingListItem = ShoppingListItem::factory()->create([
            'needed_by' => $date->format('Y-m-d'),
        ]);

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $shoppingListItem->needed_by);
        $this->assertEquals($date->format('Y-m-d'), $shoppingListItem->needed_by->format('Y-m-d'));
    }

    public function test_needed_by_can_be_null(): void
    {
        $shoppingListItem = ShoppingListItem::factory()->create([
            'needed_by' => null,
        ]);

        $this->assertNull($shoppingListItem->needed_by);
    }

    // ========== Fillable Attributes Tests ==========

    public function test_fillable_attributes_can_be_mass_assigned(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create(['location_id' => $location->id]);
        $vendor = Vendor::factory()->create(['location_id' => $location->id]);
        $user = User::factory()->create();

        $data = [
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => 'Test Item',
            'quantity' => 10,
            'notes' => 'Test notes',
            'needed_by' => now()->addDays(7)->format('Y-m-d'),
            'vendor_id' => $vendor->id,
            'added_by' => $user->id,
        ];

        $shoppingListItem = ShoppingListItem::create($data);

        $this->assertEquals($data['location_id'], $shoppingListItem->location_id);
        $this->assertEquals($data['item_id'], $shoppingListItem->item_id);
        $this->assertEquals($data['item_name'], $shoppingListItem->item_name);
        $this->assertEquals($data['quantity'], $shoppingListItem->quantity);
        $this->assertEquals($data['notes'], $shoppingListItem->notes);
        $this->assertEquals($data['vendor_id'], $shoppingListItem->vendor_id);
        $this->assertEquals($data['added_by'], $shoppingListItem->added_by);
    }

    // ========== Factory Tests ==========

    public function test_factory_creates_valid_shopping_list_item(): void
    {
        $shoppingListItem = ShoppingListItem::factory()->create();

        $this->assertNotNull($shoppingListItem->id);
        $this->assertNotNull($shoppingListItem->location_id);
        $this->assertNotNull($shoppingListItem->item_name);
        $this->assertNotNull($shoppingListItem->quantity);
        $this->assertNotNull($shoppingListItem->added_by);
    }
}

