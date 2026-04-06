<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

    public function test_clone_from_shared_creates_item_at_destination(): void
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

        $source = Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'Clone Me',
            'sku' => 'CLN-1',
            'price' => 12.5,
            'quantity_on_hand' => 99,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.clone-from-shared', $dest), [
            'source_item_id' => $source->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('items', [
            'location_id' => $dest->id,
            'name' => 'Clone Me',
            'sku' => 'CLN-1',
            'quantity_on_hand' => 0,
        ]);
    }

    public function test_clone_from_shared_forbidden_when_not_visible(): void
    {
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $other = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        $source = Item::factory()->create([
            'location_id' => $other->id,
            'name' => 'Hidden',
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.clone-from-shared', $dest), [
            'source_item_id' => $source->id,
        ]);

        $response->assertForbidden();
    }

    public function test_clone_allowed_for_trusted_partner_inventory_when_browsing_enabled(): void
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

        $source = Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'Trusted Only',
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.clone-from-shared', $dest), [
            'source_item_id' => $source->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('items', [
            'location_id' => $dest->id,
            'name' => 'Trusted Only',
        ]);
    }

    public function test_clone_forbidden_when_trust_exists_but_browsing_disabled(): void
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

        $source = Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'No Browse',
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.clone-from-shared', $dest), [
            'source_item_id' => $source->id,
        ]);

        $response->assertForbidden();
    }

    public function test_clone_copies_photo_to_new_file(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $dest = Location::factory()->create();
        $partner = Location::factory()->create();
        $dest->addUser($user, 'inventory_manager');

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $dest->id,
            'requested_location_id' => $partner->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $upload = UploadedFile::fake()->image('part.jpg');
        $storedPath = $upload->store('items', 'public');

        $source = Item::factory()->create([
            'location_id' => $partner->id,
            'name' => 'With Photo',
            'photo_path' => $storedPath,
        ]);

        $response = $this->actingAs($user)->post(route('locations.items.clone-from-shared', $dest), [
            'source_item_id' => $source->id,
            'copy_photo' => true,
        ]);

        $response->assertRedirect();
        $newItem = Item::where('location_id', $dest->id)->where('name', 'With Photo')->first();
        $this->assertNotNull($newItem);
        $this->assertNotNull($newItem->photo_path);
        $this->assertNotSame($storedPath, $newItem->photo_path);
        Storage::disk('public')->assertExists($newItem->photo_path);
    }
}
