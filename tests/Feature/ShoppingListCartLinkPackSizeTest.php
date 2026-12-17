<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The vendor cart link orders whole packs, not units (#253, part 3).
 */
class ShoppingListCartLinkPackSizeTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::factory()->create();
        $this->user = User::factory()->create();
        $this->location->addUser($this->user, 'member');
    }

    private function lineFor(Vendor $vendor, array $pivot, int $unitsNeeded, string $name = 'M3 Screw'): ShoppingListItem
    {
        $item = Item::factory()->create(['location_id' => $this->location->id, 'sku' => null, 'name' => $name]);
        $item->vendors()->attach($vendor->id, $pivot);

        return ShoppingListItem::factory()->create([
            'location_id' => $this->location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => $unitsNeeded,
            'vendor_id' => $vendor->id,
        ]);
    }

    private function cartLink(Vendor $vendor)
    {
        return $this->actingAs($this->user)->postJson(
            route('locations.shopping-list.cart-link', $this->location),
            ['vendor_id' => $vendor->id]
        )->assertOk();
    }

    public function test_shopify_cart_orders_whole_packs(): void
    {
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);
        $line = $this->lineFor($vendor, [
            'vendor_sku' => 'SCREW-25',
            'product_link' => 'https://widgets.example.com/products/screws',
            'pack_size' => 25,
        ], 30);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/screws.js' => Http::response([
                'variants' => [['id' => 111, 'sku' => 'SCREW-25', 'available' => true]],
            ], 200),
        ]);

        $this->cartLink($vendor)->assertJson([
            'platform' => 'shopify',
            // 30 needed from 25-packs → 2 packs, not 30 (or 50).
            'cart_url' => 'https://widgets.example.com/cart/111:2',
            'order_lines' => [[
                'id' => $line->id,
                'item_name' => 'M3 Screw',
                'quantity' => 2,
                'pack_size' => 25,
                'units_needed' => 30,
                'units_ordered' => 50,
            ]],
        ]);
    }

    public function test_bigcommerce_cart_line_orders_whole_packs(): void
    {
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);
        $line = $this->lineFor($vendor, ['vendor_sku' => 'TIE-100', 'pack_size' => 100], 150, 'Zip Tie');

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $expectedLine = [
            'id' => $line->id,
            'item_name' => 'Zip Tie',
            'quantity' => 2,
            'pack_size' => 100,
            'units_needed' => 150,
            'units_ordered' => 200,
        ];

        $this->cartLink($vendor)
            ->assertJson([
                'platform' => 'bigcommerce',
                'cart_lines' => [$expectedLine + [
                    'url' => 'https://store.example.com/cart.php?action=add&sku=TIE-100&qty=2',
                ]],
                'order_lines' => [$expectedLine],
            ])
            ->assertJsonMissingPath('order_lines.0.url');
    }

    public function test_items_sold_individually_still_order_the_units_needed(): void
    {
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);
        $this->lineFor($vendor, ['vendor_sku' => 'BOLT-1'], 7, 'Bolt');

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $this->cartLink($vendor)->assertJson([
            'cart_lines' => [[
                'quantity' => 7,
                'pack_size' => 1,
                'units_needed' => 7,
                'units_ordered' => 7,
                'url' => 'https://store.example.com/cart.php?action=add&sku=BOLT-1&qty=7',
            ]],
        ]);
    }

    public function test_a_whole_number_of_packs_has_no_extra(): void
    {
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);
        $this->lineFor($vendor, ['vendor_sku' => 'NUT-10', 'pack_size' => 10], 40, 'Nut');

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $this->cartLink($vendor)->assertJsonPath('cart_lines.0.quantity', 4)
            ->assertJsonPath('cart_lines.0.units_ordered', 40);
    }

    public function test_items_that_cannot_be_sent_are_not_in_the_order_lines(): void
    {
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);
        // No product link, so Shopify can't resolve it.
        $this->lineFor($vendor, ['vendor_sku' => 'SCREW-25', 'pack_size' => 25], 30);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
        ]);

        $this->cartLink($vendor)
            ->assertJsonPath('platform', 'shopify')
            ->assertJsonPath('order_lines', [])
            ->assertJsonCount(1, 'missing_items');
    }
}
