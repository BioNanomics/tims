<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_creates_history_entry(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        $history = ItemHistory::log(
            $item,
            'adjustment',
            $user,
            5,
            'Added stock',
            ['reason' => 'restock']
        );

        $this->assertInstanceOf(ItemHistory::class, $history);
        $this->assertEquals($item->id, $history->item_id);
        $this->assertEquals($location->id, $history->location_id);
        $this->assertEquals('adjustment', $history->event_type);
        $this->assertEquals($user->id, $history->user_id);
        $this->assertEquals(5, $history->quantity_change);
        $this->assertEquals('Added stock', $history->notes);
        $this->assertEquals(['reason' => 'restock'], $history->metadata);
    }

    public function test_log_works_without_optional_parameters(): void
    {
        $location = Location::factory()->create();
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        $history = ItemHistory::log($item, 'created');

        $this->assertInstanceOf(ItemHistory::class, $history);
        $this->assertEquals($item->id, $history->item_id);
        $this->assertEquals('created', $history->event_type);
        $this->assertNull($history->user_id);
        $this->assertNull($history->quantity_change);
        $this->assertNull($history->notes);
        $this->assertNull($history->metadata);
    }

    public function test_for_item_scope(): void
    {
        $location = Location::factory()->create();
        $item1 = $location->items()->create(['name' => 'Item 1', 'quantity_on_hand' => 10]);
        $item2 = $location->items()->create(['name' => 'Item 2', 'quantity_on_hand' => 5]);

        ItemHistory::log($item1, 'created');
        ItemHistory::log($item1, 'adjustment', null, 5);
        ItemHistory::log($item2, 'created');

        $item1History = ItemHistory::forItem($item1->id)->get();

        $this->assertCount(2, $item1History);
        $this->assertTrue($item1History->every(fn($h) => $h->item_id === $item1->id));
    }

    public function test_for_location_scope(): void
    {
        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();
        $item1 = $location1->items()->create(['name' => 'Item 1', 'quantity_on_hand' => 10]);
        $item2 = $location2->items()->create(['name' => 'Item 2', 'quantity_on_hand' => 5]);

        ItemHistory::log($item1, 'created');
        ItemHistory::log($item2, 'created');

        $location1History = ItemHistory::forLocation($location1->id)->get();

        $this->assertCount(1, $location1History);
        $this->assertEquals($location1->id, $location1History->first()->location_id);
    }

    public function test_by_event_type_scope(): void
    {
        $location = Location::factory()->create();
        $item = $location->items()->create(['name' => 'Test Item', 'quantity_on_hand' => 10]);

        ItemHistory::log($item, 'created');
        ItemHistory::log($item, 'adjustment', null, 5);
        ItemHistory::log($item, 'adjustment', null, -2);
        ItemHistory::log($item, 'checkout', null, -1);

        $adjustments = ItemHistory::byEventType('adjustment')->get();

        $this->assertCount(2, $adjustments);
        $this->assertTrue($adjustments->every(fn($h) => $h->event_type === 'adjustment'));
    }

    public function test_item_relationship(): void
    {
        $location = Location::factory()->create();
        $item = $location->items()->create(['name' => 'Test Item', 'quantity_on_hand' => 10]);

        $history = ItemHistory::log($item, 'created');

        $this->assertInstanceOf(Item::class, $history->item);
        $this->assertEquals($item->id, $history->item->id);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $item = $location->items()->create(['name' => 'Test Item', 'quantity_on_hand' => 10]);

        $history = ItemHistory::log($item, 'created');

        $this->assertInstanceOf(Location::class, $history->location);
        $this->assertEquals($location->id, $history->location->id);
    }

    public function test_user_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $item = $location->items()->create(['name' => 'Test Item', 'quantity_on_hand' => 10]);

        $history = ItemHistory::log($item, 'adjustment', $user, 5);

        $this->assertInstanceOf(User::class, $history->user);
        $this->assertEquals($user->id, $history->user->id);
    }
}

