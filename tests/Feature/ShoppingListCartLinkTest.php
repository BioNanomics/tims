<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Http2;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ShoppingListCartLinkTest extends TestCase
{
    use RefreshDatabase;

    private function memberFor(Location $location): User
    {
        $user = User::factory()->create();
        $location->addUser($user, 'member');

        return $user;
    }

    public function test_shopify_vendor_resolves_variant_by_matching_sku(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-1',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 3,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'SKU-1', 'available' => true],
                    ['id' => 222, 'sku' => 'SKU-2', 'available' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:3',
            'resolved_count' => 1,
            'missing_items' => [],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_out_of_stock_variant_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-1',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 3,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'SKU-1', 'available' => false],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => null,
            'resolved_count' => 0,
            'resolved_item_ids' => [],
        ]);
        $response->assertJsonPath('missing_items.0.reason', 'Currently out of stock at this vendor.');
    }

    public function test_bigcommerce_out_of_stock_item_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'BC-SKU-1',
            'product_link' => 'https://store.example.com/widget/',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com/widget/' => Http::response(
                '<html>var BCData = {"product_attributes":{"sku":"BC-SKU-1","instock":false}};</html>',
                200
            ),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'cart_lines' => [],
            'resolved_count' => 0,
            'resolved_item_ids' => [],
        ]);
        $response->assertJsonPath('missing_items.0.reason', 'Currently out of stock at this vendor.');
    }

    public function test_bigcommerce_item_with_unverifiable_stock_is_included_optimistically(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'BC-SKU-1',
            'product_link' => 'https://store.example.com/widget/',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            // Product page fetch fails outright — stock can't be confirmed either way.
            'store.example.com/widget/' => Http::response('server error', 500),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'resolved_count' => 1,
            'missing_items' => [],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_bigcommerce_vendor_uses_vendor_sku_directly(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, ['vendor_sku' => 'BC-SKU-1']);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'cart_lines' => [
                [
                    'id' => $shoppingListItem->id,
                    'item_name' => $item->name,
                    'quantity' => 2,
                    'url' => 'https://store.example.com/cart.php?action=add&sku=BC-SKU-1&qty=2',
                ],
            ],
            'view_cart_url' => 'https://store.example.com/cart.php',
            'resolved_count' => 1,
            'missing_items' => [],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_bigcommerce_falls_back_to_item_number_when_vendor_sku_is_blank(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        // Real SKU is in item_number here, not vendor_sku.
        $item->vendors()->attach($vendor->id, ['item_number' => 'BC-SKU-1']);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 3,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'cart_lines' => [
                [
                    'id' => $shoppingListItem->id,
                    'item_name' => $item->name,
                    'quantity' => 3,
                    'url' => 'https://store.example.com/cart.php?action=add&sku=BC-SKU-1&qty=3',
                ],
            ],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_bigcommerce_falls_back_to_item_sku_when_vendor_sku_and_item_number_are_blank(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        // Real SKU is on the item's own "sku" field, not either pivot field.
        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => 'BC-SKU-1']);
        $item->vendors()->attach($vendor->id);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 5,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'cart_lines' => [
                [
                    'id' => $shoppingListItem->id,
                    'item_name' => $item->name,
                    'quantity' => 5,
                    'url' => 'https://store.example.com/cart.php?action=add&sku=BC-SKU-1&qty=5',
                ],
            ],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_bigcommerce_item_without_sku_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id); // no vendor_sku

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJsonCount(1, 'missing_items');
        $response->assertJsonPath('missing_items.0.reason', 'No SKU or item number on file for this vendor.');
        $response->assertJsonPath('resolved_count', 0);
    }

    public function test_unsupported_platform_reports_all_items_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://plainsite.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, ['vendor_sku' => 'ANY-SKU']);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'plainsite.example.com/products.json' => Http::response('not found', 404),
            'plainsite.example.com' => Http::response('<html>nothing interesting here</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'unsupported',
            'resolved_count' => 0,
        ]);
        $response->assertJsonCount(1, 'missing_items');
    }

    public function test_non_member_cannot_request_cart_link(): void
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);
        $outsider = User::factory()->create();

        $response = $this->actingAs($outsider)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertForbidden();
    }

    public function test_vendor_id_is_required(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            []
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('vendor_id');
    }

    public function test_vendor_id_must_exist(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => 999999]
        );

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('vendor_id');
    }

    public function test_vendor_with_no_website_or_product_link_reports_all_items_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => null]);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, ['vendor_sku' => 'ANY-SKU']); // no product_link either

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'unsupported', 'resolved_count' => 0]);
        $response->assertJsonPath('missing_items.0.reason', 'This vendor has no website on file, so items can\'t be added automatically.');
    }

    public function test_base_url_falls_back_to_an_items_product_link_when_vendor_has_no_website(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => null]);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-1',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [['id' => 111, 'sku' => 'SKU-1', 'available' => true]],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:1',
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_uses_variant_id_already_present_in_the_stored_product_link(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            // No vendor_sku on file at all — the link's own ?variant= is what resolves it.
            'product_link' => 'https://widgets.example.com/products/widget?variant=333',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 5,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'OTHER-SKU', 'available' => true],
                    ['id' => 333, 'sku' => 'CORRECT-SKU', 'available' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/333:5',
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_sku_that_matches_no_variant_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-DOES-NOT-EXIST',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [['id' => 111, 'sku' => 'SKU-1', 'available' => true]],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'cart_url' => null, 'resolved_count' => 0]);
        $response->assertJsonPath(
            'missing_items.0.reason',
            "Couldn't determine which product option to order (no matching SKU or item number on file)."
        );
    }

    public function test_shopify_falls_back_to_item_number_when_vendor_sku_does_not_match(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            // Vendor SKU and item number are two separate, similarly-labeled fields;
            // the real SKU can end up in either depending on who entered it. Here
            // it's in item_number, with vendor_sku empty.
            'item_number' => 'SKU-1',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 4,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'SKU-1', 'available' => true],
                    ['id' => 222, 'sku' => 'SKU-2', 'available' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:4',
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_falls_back_to_item_sku_when_vendor_sku_and_item_number_do_not_match(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        // The real SKU is on the item's own "sku" field this time, not either of
        // the item/vendor pivot's two fields.
        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => 'SKU-1']);
        $item->vendors()->attach($vendor->id, [
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 6,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'SKU-1', 'available' => true],
                    ['id' => 222, 'sku' => 'SKU-2', 'available' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:6',
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_single_variant_product_resolves_without_a_sku_on_file(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            // No vendor_sku, no ?variant= — only safe because there's exactly one variant.
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [['id' => 111, 'sku' => 'SKU-1', 'available' => true]],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:2',
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_shopify_multi_variant_product_without_sku_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response([
                'variants' => [
                    ['id' => 111, 'sku' => 'SKU-1', 'available' => true],
                    ['id' => 222, 'sku' => 'SKU-2', 'available' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'cart_url' => null, 'resolved_count' => 0]);
    }

    public function test_shopify_fetch_failure_is_reported_missing_with_a_distinct_reason(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-1',
            'product_link' => 'https://widgets.example.com/products/widget',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response('server error', 500),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'cart_url' => null, 'resolved_count' => 0]);
        // Distinct from the "no matching SKU" reason — this is a fetch failure, not
        // a data problem, so the user's next step should be different (retry, not
        // fix a SKU).
        $response->assertJsonPath(
            'missing_items.0.reason',
            "Couldn't reach the vendor's site to verify this item right now."
        );
    }

    public function test_shopify_platform_check_retries_a_429_over_http_2(): void
    {
        $this->skipWithoutHttp2();
        [$location, $user, $vendor] = $this->shopifyListFor(['widget']);

        Http::fake([
            'widgets.example.com/products.json' => Http::sequence()
                ->push('local_rate_limited', 429)
                ->push(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response($this->singleVariant(111), 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'shopify',
            'cart_url' => 'https://widgets.example.com/cart/111:1',
            'missing_items' => [],
        ]);
        $this->assertSame(['1.1', '2.0'], $this->httpVersionsSentTo('/products.json'));
    }

    public function test_only_rate_limited_shopify_product_lookups_are_retried_over_http_2(): void
    {
        $this->skipWithoutHttp2();
        [$location, $user, $vendor] = $this->shopifyListFor(['fine', 'limited', 'gone']);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/fine.js' => Http::response($this->singleVariant(111), 200),
            'widgets.example.com/products/limited.js' => Http::sequence()
                ->push('local_rate_limited', 429)
                ->push($this->singleVariant(222), 200),
            'widgets.example.com/products/gone.js' => Http::response('Not found', 404),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'resolved_count' => 2]);
        // The retried response must land on its own line, not another item's.
        $this->assertEqualsCanonicalizing(
            ['111:1', '222:2'],
            explode(',', str_replace('https://widgets.example.com/cart/', '', $response->json('cart_url')))
        );
        $this->assertSame(['gone'], array_column($response->json('missing_items'), 'item_name'));

        $this->assertSame(['1.1'], $this->httpVersionsSentTo('/products/fine.js'));
        $this->assertSame(['1.1', '2.0'], $this->httpVersionsSentTo('/products/limited.js'));
        $this->assertSame(['1.1'], $this->httpVersionsSentTo('/products/gone.js'));
    }

    public function test_shopify_product_lookup_still_rate_limited_after_one_retry_is_reported_missing(): void
    {
        $this->skipWithoutHttp2();
        [$location, $user, $vendor] = $this->shopifyListFor(['widget']);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            'widgets.example.com/products/widget.js' => Http::response('local_rate_limited', 429),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'cart_url' => null, 'resolved_count' => 0]);
        $response->assertJsonPath('missing_items.0.reason', "Couldn't reach the vendor's site to verify this item right now.");
        $this->assertSame(['1.1', '2.0'], $this->httpVersionsSentTo('/products/widget.js'));
    }

    private function skipWithoutHttp2(): void
    {
        if (!Http2::supported()) {
            $this->markTestSkipped('libcurl is built without HTTP/2 support.');
        }
    }

    /**
     * One shopping list line per product handle, needing 1, 2, 3... units in that order.
     *
     * @param string[] $handles
     * @return array{Location, User, Vendor}
     */
    private function shopifyListFor(array $handles): array
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        foreach ($handles as $position => $handle) {
            $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
            $item->vendors()->attach($vendor->id, [
                'product_link' => "https://widgets.example.com/products/{$handle}",
            ]);

            ShoppingListItem::factory()->create([
                'location_id' => $location->id,
                'item_id' => $item->id,
                'item_name' => $handle,
                'quantity' => $position + 1,
                'vendor_id' => $vendor->id,
            ]);
        }

        return [$location, $this->memberFor($location), $vendor];
    }

    /** @return array{variants: array<int, array{id: int, sku: string, available: bool}>} */
    private function singleVariant(int $id): array
    {
        return ['variants' => [['id' => $id, 'sku' => "SKU-{$id}", 'available' => true]]];
    }

    /** @return string[] */
    private function httpVersionsSentTo(string $path): array
    {
        return Http::recorded(fn ($request) => parse_url($request->url(), PHP_URL_PATH) === $path)
            ->map(fn ($pair) => $pair[0]->toPsrRequest()->getProtocolVersion())
            ->values()
            ->all();
    }

    public function test_bigcommerce_sku_that_differs_from_the_product_page_is_reported_missing(): void
    {
        $response = $this->bigCommerceCartFor(
            ['vendor_sku' => 'BIN-7', 'item_number' => 'BC-1833'],
            '<html>var BCData = {"product_attributes":{"sku":"BC-1833-PK2","instock":true}};</html>'
        );

        $response->assertJson(['platform' => 'bigcommerce', 'cart_lines' => [], 'resolved_count' => 0]);
        $reason = $response->json('missing_items.0.reason');
        $this->assertStringContainsString('(BIN-7, BC-1833)', $reason);
        $this->assertStringContainsString('(BC-1833-PK2)', $reason);
    }

    public function test_bigcommerce_sends_whichever_sku_on_file_matches_the_product_page(): void
    {
        $response = $this->bigCommerceCartFor(
            ['vendor_sku' => 'OUR-OWN-CODE', 'item_number' => 'bc-1833-pk2'],
            '<html>var BCData = {"product_attributes":{"sku":"BC-1833-PK2","instock":true}};</html>'
        );

        $response->assertJson(['resolved_count' => 1, 'missing_items' => []]);
        $response->assertJsonPath('cart_lines.0.url', 'https://store.example.com/cart.php?action=add&sku=BC-1833-PK2&qty=2');
    }

    public function test_bigcommerce_option_sku_is_not_compared_with_the_base_product_sku(): void
    {
        $response = $this->bigCommerceCartFor(
            ['vendor_sku' => 'BC-1404'],
            '<html><input type="radio" name="attribute[384]" value="1519">'
                . 'var BCData = {"product_attributes":{"sku":"BC-1000","instock":true}};</html>'
        );

        $response->assertJson(['resolved_count' => 1, 'missing_items' => []]);
        $response->assertJsonPath('cart_lines.0.url', 'https://store.example.com/cart.php?action=add&sku=BC-1404&qty=2');
    }

    public function test_bigcommerce_sends_the_item_number_instead_of_a_barcode_saved_as_the_sku(): void
    {
        // Options page, so the page can't confirm which number is the real SKU.
        $response = $this->bigCommerceCartFor(
            ['vendor_sku' => '722787608025', 'item_number' => 'REV-21-2205'],
            '<html><input type="radio" name="attribute[384]" value="1519">'
                . 'var BCData = {"product_attributes":{"sku":null,"instock":true}};</html>'
        );

        $response->assertJson(['resolved_count' => 1, 'missing_items' => []]);
        $response->assertJsonPath('cart_lines.0.url', 'https://store.example.com/cart.php?action=add&sku=REV-21-2205&qty=2');
    }

    public function test_bigcommerce_item_is_included_when_the_product_page_has_no_sku(): void
    {
        $response = $this->bigCommerceCartFor(
            ['vendor_sku' => 'BC-1833'],
            '<html>var BCData = {"product_attributes":{"sku":null,"instock":true}};</html>'
        );

        $response->assertJson(['resolved_count' => 1, 'missing_items' => []]);
    }

    /**
     * Request the cart link for one BigCommerce line needing 2 units.
     *
     * @param array<string, string> $vendorFields
     */
    private function bigCommerceCartFor(array $vendorFields, string $productPage): TestResponse
    {
        $location = Location::factory()->create();
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);
        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, ['product_link' => 'https://store.example.com/widget/', ...$vendorFields]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 2,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com/widget/' => Http::response($productPage, 200),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        return $this->actingAs($this->memberFor($location))->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        )->assertOk();
    }

    public function test_bigcommerce_item_is_included_when_bcdata_has_no_instock_field(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'BC-SKU-1',
            'product_link' => 'https://store.example.com/widget/',
        ]);

        $shoppingListItem = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            // BCData is present (confirms BigCommerce), but this theme's product_attributes
            // doesn't carry an `instock` key at all.
            'store.example.com/widget/' => Http::response(
                '<html>var BCData = {"product_attributes":{"sku":"BC-SKU-1"}};</html>',
                200
            ),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'bigcommerce',
            'resolved_count' => 1,
            'missing_items' => [],
            'resolved_item_ids' => [$shoppingListItem->id],
        ]);
    }

    public function test_bigcommerce_preserves_shopping_list_order_across_mixed_lines(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        // Item A: no product_link on file — included without a stock check.
        $itemA = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $itemA->vendors()->attach($vendor->id, ['vendor_sku' => 'SKU-A']);
        $listItemA = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $itemA->id,
            'item_name' => 'Item A',
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        // Item B: has a product_link, confirmed in stock via BCData.
        $itemB = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $itemB->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-B',
            'product_link' => 'https://store.example.com/item-b/',
        ]);
        $listItemB = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $itemB->id,
            'item_name' => 'Item B',
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        // Item C: no product_link on file — included without a stock check.
        $itemC = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $itemC->vendors()->attach($vendor->id, ['vendor_sku' => 'SKU-C']);
        $listItemC = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $itemC->id,
            'item_name' => 'Item C',
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'store.example.com/products.json' => Http::response('not found', 404),
            'store.example.com/item-b/' => Http::response(
                '<html>var BCData = {"product_attributes":{"sku":"SKU-B","instock":true}};</html>',
                200
            ),
            'store.example.com' => Http::response('<html>var BCData = {"foo":"bar"};</html>', 200),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJsonPath('resolved_count', 3);
        $response->assertJsonPath('cart_lines.0.id', $listItemA->id);
        $response->assertJsonPath('cart_lines.1.id', $listItemB->id);
        $response->assertJsonPath('cart_lines.2.id', $listItemC->id);
    }

    public function test_vendor_filtered_to_zero_shopping_list_items_returns_empty_result(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);
        // No shopping list items created for this vendor at all.

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson([
            'platform' => 'unsupported',
            'cart_url' => null,
            'cart_lines' => [],
            'view_cart_url' => null,
            'missing_items' => [],
            'resolved_count' => 0,
            'resolved_item_ids' => [],
        ]);
    }

    public function test_vendor_website_pointed_at_a_private_ip_is_rejected(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        // A literal cloud-metadata-style internal address, not a real hostname.
        $vendor = Vendor::factory()->create(['website' => 'http://169.254.169.254/latest/meta-data/']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, ['vendor_sku' => 'ANY-SKU']);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake(); // any outbound request at all is a bug here — fail the test

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'unsupported', 'resolved_count' => 0]);
        Http::assertNothingSent();
    }

    public function test_item_product_link_pointed_at_a_private_ip_is_ignored(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id, 'sku' => null]);
        $item->vendors()->attach($vendor->id, [
            'vendor_sku' => 'SKU-1',
            // A literal internal address instead of a real product page.
            'product_link' => 'http://127.0.0.1:9000/internal-admin',
        ]);

        ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        Http::fake([
            'widgets.example.com/products.json' => Http::response(['products' => []], 200),
            // If the service ever requests the private link, fail loudly.
            '127.0.0.1:9000/*' => Http::response('should never be requested', 500),
        ]);

        $response = $this->actingAs($user)->postJson(
            route('locations.shopping-list.cart-link', $location),
            ['vendor_id' => $vendor->id]
        );

        $response->assertOk();
        $response->assertJson(['platform' => 'shopify', 'cart_url' => null, 'resolved_count' => 0]);
        $response->assertJsonPath('missing_items.0.reason', 'No product link on file for this vendor.');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
    }
}
