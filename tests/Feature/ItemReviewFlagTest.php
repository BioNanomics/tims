<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ItemReviewFlagTest extends TestCase
{
    use RefreshDatabase;

    private function setUpLocation(string $role = 'admin'): array
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, $role);

        return [$user, $location];
    }

    private function makeItem(Location $location, string $name = 'Widget', int $quantity = 10): Item
    {
        return $location->items()->create([
            'name' => $name,
            'quantity_on_hand' => $quantity,
            'consumable' => false,
        ]);
    }

    public function test_bulk_count_can_flag_items_without_counting_them(): void
    {
        [$user, $location] = $this->setUpLocation();
        $item = $this->makeItem($location);

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'flags' => [$item->id => ['note' => '  Box labelled wrong  ']],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '1 item flagged for review.');

        $item->refresh();
        $this->assertTrue($item->needs_review);
        $this->assertSame('Box labelled wrong', $item->review_note);
        $this->assertSame($user->id, $item->review_flagged_by);
        $this->assertNotNull($item->review_flagged_at);
        $this->assertSame(10, $item->quantity_on_hand);

        $history = ItemHistory::where('item_id', $item->id)->where('event_type', 'review_flagged')->first();
        $this->assertNotNull($history);
        $this->assertSame('inventory count', $history->metadata['context']);
        $this->assertFalse(ItemHistory::where('item_id', $item->id)->where('event_type', 'inventory_count')->exists());
    }

    public function test_bulk_count_saves_counts_and_flags_together(): void
    {
        [$user, $location] = $this->setUpLocation();
        $counted = $this->makeItem($location, 'Counted');
        $countedAndFlagged = $this->makeItem($location, 'Counted and flagged');

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'counts' => [$counted->id => 7, $countedAndFlagged->id => 3],
                'flags' => [$countedAndFlagged->id => ['note' => null]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(7, $counted->refresh()->quantity_on_hand);
        $this->assertFalse($counted->needs_review);

        $countedAndFlagged->refresh();
        $this->assertSame(3, $countedAndFlagged->quantity_on_hand);
        $this->assertTrue($countedAndFlagged->needs_review);
        $this->assertNull($countedAndFlagged->review_note);
    }

    public function test_bulk_count_requires_a_count_or_a_flag(): void
    {
        [$user, $location] = $this->setUpLocation();

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [])
            ->assertSessionHasErrors('counts');
    }

    public function test_bulk_count_rejects_flags_for_items_in_another_location(): void
    {
        [$user, $location] = $this->setUpLocation();
        $otherItem = $this->makeItem(Location::factory()->create());

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'flags' => [$otherItem->id => ['note' => 'not mine']],
            ])
            ->assertSessionHasErrors('counts');

        $this->assertFalse($otherItem->refresh()->needs_review);
    }

    public function test_members_cannot_flag_items(): void
    {
        [$user, $location] = $this->setUpLocation('member');
        $item = $this->makeItem($location);

        $this->actingAs($user)
            ->post(route('locations.items.inventory.store', $location), [
                'flags' => [$item->id => ['note' => 'x']],
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('locations.items.review.flag', [$location, $item]), ['note' => 'x'])
            ->assertForbidden();

        $this->assertFalse($item->refresh()->needs_review);
    }

    public function test_item_can_be_flagged_and_resolved_from_item_page(): void
    {
        [$user, $location] = $this->setUpLocation('inventory_manager');
        $item = $this->makeItem($location);

        $this->actingAs($user)
            ->post(route('locations.items.review.flag', [$location, $item]), ['note' => 'Check bin'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($item->refresh()->needs_review);

        $this->actingAs($user)
            ->get(route('locations.items.show', [$location, $item]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('item.needs_review', true)
                ->where('item.review_note', 'Check bin')
                ->where('item.review_flagged_by_user.name', $user->name));

        $this->actingAs($user)
            ->post(route('locations.items.review.resolve', [$location, $item]), ['resolution' => 'Found 2 more in bin B'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Review resolved.');

        $item->refresh();
        $this->assertFalse($item->needs_review);
        $this->assertNull($item->review_note);
        $this->assertNull($item->review_flagged_by);
        $this->assertNull($item->review_flagged_at);

        $history = ItemHistory::where('item_id', $item->id)->where('event_type', 'review_resolved')->first();
        $this->assertSame('Check bin', $history->metadata['review_note']);
        $this->assertSame('Found 2 more in bin B', $history->metadata['resolution']);
    }

    public function test_reflagging_keeps_earlier_notes_and_lists_each_flag(): void
    {
        [$first, $location] = $this->setUpLocation();
        $second = User::factory()->create();
        $location->addUser($second, 'inventory_manager');
        $item = $this->makeItem($location);

        // An earlier, already-resolved flag must not show up in the open list.
        $item->flagForReview($first, 'old issue');
        $item->resolveReview($first, 'fixed');

        $this->actingAs($first)
            ->post(route('locations.items.inventory.store', $location), [
                'flags' => [$item->id => ['note' => 'Label says 1/2 in']],
            ])->assertSessionHasNoErrors();
        // Re-flagging without a note adds nothing.
        $this->actingAs($second)
            ->post(route('locations.items.inventory.store', $location), [
                'flags' => [$item->id => ['note' => null]],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', 'Nothing saved: those items are already flagged. Add a note to add to their review.')
            ->assertSessionMissing('success');
        $this->actingAs($second)
            ->post(route('locations.items.review.flag', [$location, $item]), ['note' => '   '])
            ->assertSessionHasErrors('note');
        $this->actingAs($second)
            ->post(route('locations.items.review.flag', [$location, $item]), ['note' => 'Also 3 missing'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Review note added.');

        $item->refresh();
        $this->assertSame("Label says 1/2 in\nAlso 3 missing", $item->review_note);
        $this->assertSame($first->id, $item->review_flagged_by);

        $this->actingAs($second)
            ->get(route('locations.items.show', [$location, $item]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reviewFlags', 2)
                ->where('reviewFlags.0.note', 'Label says 1/2 in')
                ->where('reviewFlags.0.user', $first->name)
                ->where('reviewFlags.1.note', 'Also 3 missing')
                ->where('reviewFlags.1.user', $second->name));

        $this->actingAs($first)
            ->post(route('locations.items.review.resolve', [$location, $item]), ['resolution' => 'done']);

        $history = ItemHistory::where('item_id', $item->id)->where('event_type', 'review_resolved')->latest('id')->first();
        $this->assertSame("Label says 1/2 in\nAlso 3 missing", $history->metadata['review_note']);

        $this->actingAs($first)
            ->get(route('locations.items.show', [$location, $item]))
            ->assertInertia(fn (Assert $page) => $page->has('reviewFlags', 0));
    }

    public function test_members_cannot_resolve_and_other_locations_get_404(): void
    {
        [$member, $location] = $this->setUpLocation('member');
        $item = $this->makeItem($location);
        $item->flagForReview($member, 'flag');

        $this->actingAs($member)
            ->post(route('locations.items.review.resolve', [$location, $item]))
            ->assertForbidden();
        $this->assertTrue($item->refresh()->needs_review);

        [$admin, $otherLocation] = $this->setUpLocation();
        $this->actingAs($admin)
            ->post(route('locations.items.review.resolve', [$otherLocation, $item]))
            ->assertNotFound();
        $this->assertTrue($item->refresh()->needs_review);
    }

    public function test_items_index_and_inventory_page_filter_by_needs_review(): void
    {
        [$user, $location] = $this->setUpLocation();
        $flagged = $this->makeItem($location, 'Flagged');
        $this->makeItem($location, 'Fine');
        $flagged->flagForReview($user, 'check');

        $this->actingAs($user)
            ->get(route('locations.items.index', [$location, 'needs_review' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.needs_review', '1')
                ->has('items.data', 1)
                ->where('items.data.0.id', $flagged->id)
                ->where('items.data.0.needs_review', true));

        $this->actingAs($user)
            ->get(route('locations.items.inventory.index', [$location, 'needs_review' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.review_note', 'check'));

        $this->actingAs($user)
            ->get(route('locations.items.inventory.index', $location))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 2));
    }
}
