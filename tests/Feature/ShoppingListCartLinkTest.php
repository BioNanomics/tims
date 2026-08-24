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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

    public function test_bigcommerce_item_without_sku_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id]);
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
        $response->assertJsonPath('missing_items.0.reason', 'No SKU on file for this vendor.');
        $response->assertJsonPath('resolved_count', 0);
    }

    public function test_unsupported_platform_reports_all_items_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://plainsite.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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
            "Couldn't determine which product option to order (no matching SKU on file)."
        );
    }

    public function test_shopify_single_variant_product_resolves_without_a_sku_on_file(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id]);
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

        $item = Item::factory()->create(['location_id' => $location->id]);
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

    public function test_shopify_variant_lookup_failure_is_reported_missing(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://widgets.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id]);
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
        $response->assertJsonPath(
            'missing_items.0.reason',
            "Couldn't determine which product option to order (no matching SKU on file)."
        );
    }

    public function test_bigcommerce_item_is_included_when_bcdata_has_no_instock_field(): void
    {
        $location = Location::factory()->create();
        $user = $this->memberFor($location);
        $vendor = Vendor::factory()->create(['website' => 'https://store.example.com']);

        $item = Item::factory()->create(['location_id' => $location->id]);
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
        $itemA = Item::factory()->create(['location_id' => $location->id]);
        $itemA->vendors()->attach($vendor->id, ['vendor_sku' => 'SKU-A']);
        $listItemA = ShoppingListItem::factory()->create([
            'location_id' => $location->id,
            'item_id' => $itemA->id,
            'item_name' => 'Item A',
            'quantity' => 1,
            'vendor_id' => $vendor->id,
        ]);

        // Item B: has a product_link, confirmed in stock via BCData.
        $itemB = Item::factory()->create(['location_id' => $location->id]);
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
        $itemC = Item::factory()->create(['location_id' => $location->id]);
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
}
