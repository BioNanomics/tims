<?php

namespace Tests\Unit\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Services\SearchSynonymService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchSynonymServiceApplySearchTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = Location::factory()->create();
    }

    public function test_apply_search_matches_by_name(): void
    {
        $match = $this->location->items()->create([
            'name' => 'Blue widget',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => 'Red gadget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, 'blue', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($match->id, $results->first()->id);
    }

    public function test_apply_search_matches_by_sku(): void
    {
        $match = $this->location->items()->create([
            'name' => 'Widget',
            'sku' => 'WDG-100',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => 'Gadget',
            'sku' => 'GDG-200',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, 'WDG', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($match->id, $results->first()->id);
    }

    public function test_apply_search_with_synonym_expansion(): void
    {
        $match = $this->location->items()->create([
            'name' => '1 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => 'Red gadget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, '1 in pipe', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($match->id, $results->first()->id);
    }

    public function test_apply_search_with_space_insensitive_matching(): void
    {
        $match = $this->location->items()->create([
            'name' => 'CAN Coder Module',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => 'Red gadget',
            'quantity_on_hand' => 3,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, 'cancoder', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($match->id, $results->first()->id);
    }

    public function test_apply_search_requires_all_words_to_match(): void
    {
        $this->location->items()->create([
            'name' => '1 inch pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => '2 foot ladder',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // "3 in" should not match "1 inch pipe" (number mismatch)
        $query = $this->location->items();
        SearchSynonymService::applySearch($query, '3 in', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(0, $results);
    }

    public function test_apply_search_with_searchable_relations(): void
    {
        $user = User::factory()->create();

        $item = $this->location->items()->create([
            'name' => 'Steel pipe',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $vendor = \App\Models\Vendor::create([
            'name' => 'Test Vendor',
            'location_id' => $this->location->id,
            'created_by_user_id' => $user->id,
        ]);

        $item->vendors()->attach($vendor->id, [
            'item_number' => 'VENDOR-123',
            'vendor_sku' => 'VS-456',
        ]);

        $this->location->items()->create([
            'name' => 'Red gadget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        // Search by vendor item_number
        $query = $this->location->items();
        SearchSynonymService::applySearch($query, 'VENDOR-123', ['name', 'sku', 'notes'], [
            'vendors' => ['item_vendor.item_number', 'item_vendor.vendor_sku'],
        ]);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($item->id, $results->first()->id);
    }

    public function test_apply_search_with_empty_search_does_not_filter(): void
    {
        $this->location->items()->create([
            'name' => 'Widget',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $this->location->items()->create([
            'name' => 'Gadget',
            'quantity_on_hand' => 5,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, '   ', ['name', 'sku', 'notes']);
        $results = $query->get();

        // Empty search after normalization should not filter
        $this->assertCount(2, $results);
    }

    public function test_apply_search_case_insensitive(): void
    {
        $match = $this->location->items()->create([
            'name' => 'Blue Widget',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $query = $this->location->items();
        SearchSynonymService::applySearch($query, 'blue widget', ['name', 'sku', 'notes']);
        $results = $query->get();

        $this->assertCount(1, $results);
        $this->assertEquals($match->id, $results->first()->id);
    }
}
