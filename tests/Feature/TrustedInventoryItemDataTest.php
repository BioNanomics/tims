<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedInventoryItemDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_items_have_exactly_the_fields_the_page_uses(): void
    {
        $user = User::factory()->create();
        $ownLocation = Location::factory()->create();
        $trustedLocation = Location::factory()->create();
        $ownLocation->addUser($user, 'inventory_manager');
        TrustRelationship::create([
            'requester_location_id' => $ownLocation->id,
            'requested_location_id' => $trustedLocation->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        $item = Item::factory()->create(['location_id' => $trustedLocation->id, 'quantity_on_hand' => 10]);
        $item->categories()->attach(Category::create(['location_id' => $trustedLocation->id, 'name' => 'Hardware']));
        $item->storageLocations()->attach(StorageLocation::create(['location_id' => $trustedLocation->id, 'name' => 'Shelf A']));
        $item->vendors()->attach(Vendor::factory()->create(), ['item_number' => 'ABC-1', 'preference' => 'preferred']);
        ItemCheckout::factory()->create(['item_id' => $item->id, 'quantity' => 3, 'returned_at' => null]);

        $response = $this->actingAs($user)->get(route('trusted-inventory.index', $trustedLocation))->assertOk();
        $data = json_decode(json_encode($response->viewData('page')['props']['items']['data'][0]), true);

        $this->assertEqualsCanonicalizing([
            'id', 'name', 'sku', 'quantity_on_hand', 'restock_threshold', 'price', 'consumable',
            'checked_out_quantity', 'pending_transfer_quantity', 'available_quantity', 'on_order_quantity',
            'storage_location', 'categories', 'storage_locations', 'vendors',
        ], array_keys($data));
        $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($data['categories'][0]));
        $this->assertEqualsCanonicalizing(['id', 'name', 'path'], array_keys($data['storage_locations'][0]));
        $this->assertEqualsCanonicalizing(['id', 'name', 'is_global', 'pivot'], array_keys($data['vendors'][0]));
        $this->assertEqualsCanonicalizing(['item_number', 'vendor_sku', 'product_link', 'preference'], array_keys($data['vendors'][0]['pivot']));

        $this->assertSame(3, $data['checked_out_quantity']);
        $this->assertSame(7, $data['available_quantity']);
        $this->assertSame('ABC-1', $data['vendors'][0]['pivot']['item_number']);
    }
}
