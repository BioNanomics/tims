<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemCloneTest extends TestCase
{
    use RefreshDatabase;

    public function test_clone_search_finds_trusted_partner_items(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $partner = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $dest->id,
            'requested_location_id' => $partner->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'Partner Motor ZZ',
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.items.clone-search', $dest).'?q=ZZ');

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment(['name' => 'Partner Motor ZZ', 'visibility' => 'trusted']);
    }

    public function test_clone_search_finds_items_with_approved_global_vendor(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $other = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        $vendor = Vendor::factory()->global()->create();
        $item = Item::factory()->create([
            'location_id' => $other->id,
            'name' => 'Global Vendor Part',
        ]);
        $item->vendors()->attach($vendor->id, [
            'item_number' => 'GV-1',
            'vendor_sku' => null,
            'product_link' => null,
            'preference' => null,
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.items.clone-search', $dest).'?q=Global');

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment(['visibility' => 'global_vendor']);
    }

    public function test_clone_search_excludes_private_items_without_global_vendor_or_trust(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $other = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        Item::factory()->create([
            'location_id' => $other->id,
            'name' => 'Secret Widget Private',
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.items.clone-search', $dest).'?q=Secret');

        $response->assertOk();
        $response->assertJsonCount(0, 'items');
    }

    public function test_clone_search_excludes_trusted_partner_items_when_browsing_disabled(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $partner = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $dest->id,
            'requested_location_id' => $partner->id,
            'requested_allow_inventory_browsing' => false,
        ]);

        Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'No Browse Widget XY',
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.items.clone-search', $dest).'?q=XY');

        $response->assertOk();
        $response->assertJsonCount(0, 'items');
    }

    public function test_clone_search_includes_local_inventory_for_prefill(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        Item::factory()->create([
            'location_id' => $dest->id,
            'name' => 'Local Stock ABC',
        ]);

        $response = $this->actingAs($user)->getJson(route('locations.items.clone-search', $dest).'?q=ABC');

        $response->assertOk();
        $response->assertJsonCount(1, 'items');
        $response->assertJsonFragment(['name' => 'Local Stock ABC', 'visibility' => 'local']);
    }
}
