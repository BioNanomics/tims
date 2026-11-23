<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ItemNoStorageLocationFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    /** @var array<string, Item> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create();
        $this->location->addUser($this->user, 'admin');

        $shelf = $this->location->storageLocations()->create(['name' => 'Shelf', 'sort_order' => 0]);
        $bin = $this->location->storageLocations()->create(['name' => 'Bin', 'parent_id' => $shelf->id, 'sort_order' => 0]);
        $robot = $this->location->storageLocations()->create(['name' => 'Robot', 'type' => 'robot', 'sort_order' => 1]);

        $make = fn (string $name, array $attrs = []) => $this->items[$name] = $this->location->items()->create(array_merge([
            'name' => $name,
            'quantity_on_hand' => 5,
            'consumable' => false,
        ], $attrs));

        $make('Nowhere');
        $make('Blank freeform', ['storage_location' => '']);
        $make('Freeform only', ['storage_location' => 'Cabinet 3']);
        $make('Robot only')->storageLocations()->attach($robot->id);
        $make('On bin')->storageLocations()->attach($bin->id);
        $make('Robot and shelf')->storageLocations()->attach([$robot->id, $shelf->id]);
    }

    private function namesFor(string $routeName, array $params): array
    {
        $names = [];
        $this->actingAs($this->user)
            ->get(route($routeName, array_merge([$this->location], $params)))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$names) {
                $names = collect($page->toArray()['props']['items']['data'])->pluck('name')->sort()->values()->all();
            });

        return $names;
    }

    public function test_items_index_shows_items_with_no_storage_location_including_robot_only(): void
    {
        $names = $this->namesFor('locations.items.index', ['no_storage_location' => 1, 'hide_no_available' => 0]);

        $this->assertSame(['Blank freeform', 'Nowhere', 'Robot only'], $names);
    }

    public function test_filter_value_is_returned_so_it_survives_navigation(): void
    {
        $this->actingAs($this->user)
            ->get(route('locations.items.index', [$this->location, 'no_storage_location' => 1]))
            ->assertInertia(fn (Assert $page) => $page->where('filters.no_storage_location', '1'));
    }

    public function test_combined_with_selected_storage_locations_it_matches_either(): void
    {
        $shelfId = $this->location->storageLocations()->where('name', 'Shelf')->value('id');

        $names = $this->namesFor('locations.items.index', [
            'no_storage_location' => 1,
            'storage_location_ids' => [$shelfId],
            'hide_no_available' => 0,
        ]);

        // Shelf includes its child Bin.
        $this->assertSame(['Blank freeform', 'Nowhere', 'On bin', 'Robot and shelf', 'Robot only'], $names);
    }

    public function test_combines_with_other_filters_using_and(): void
    {
        $this->items['Nowhere']->update(['consumable' => true]);

        $names = $this->namesFor('locations.items.index', [
            'no_storage_location' => 1,
            'consumable' => 'true',
            'hide_no_available' => 0,
        ]);

        $this->assertSame(['Nowhere'], $names);
    }

    public function test_bulk_inventory_page_supports_the_filter(): void
    {
        $names = $this->namesFor('locations.items.inventory.index', ['no_storage_location' => 1]);

        $this->assertSame(['Blank freeform', 'Nowhere', 'Robot only'], $names);
    }

    public function test_storage_location_ids_that_no_longer_exist_match_nothing(): void
    {
        $this->assertSame([], $this->namesFor('locations.items.index', ['storage_location_ids' => [999999], 'hide_no_available' => 0]));
        $this->assertSame([], $this->namesFor('locations.items.inventory.index', ['storage_location_ids' => [999999]]));

        // Combined with "No storage location", only the no-location items remain.
        $this->assertSame(['Blank freeform', 'Nowhere', 'Robot only'], $this->namesFor('locations.items.index', [
            'storage_location_ids' => [999999],
            'no_storage_location' => 1,
            'hide_no_available' => 0,
        ]));
    }

    public function test_storage_location_options_ignore_the_storage_location_filter(): void
    {
        $optionNames = function (array $params): array {
            $names = [];
            $this->actingAs($this->user)
                ->get(route('locations.items.index', array_merge([$this->location, 'hide_no_available' => 0], $params)))
                ->assertInertia(function (Assert $page) use (&$names) {
                    $walk = function (array $nodes) use (&$walk, &$names) {
                        foreach ($nodes as $node) {
                            $names[] = $node['name'];
                            $walk($node['children'] ?? []);
                        }
                    };
                    $walk($page->toArray()['props']['storageLocations'] ?? []);
                });
            sort($names);

            return $names;
        };

        $all = $optionNames([]);
        $this->assertSame(['Bin', 'Robot', 'Shelf'], $all);

        // Ticking "No storage location" keeps the shelves available to add.
        $this->assertSame($all, $optionNames(['no_storage_location' => 1]));

        // Other filters still narrow the options.
        $this->items['Nowhere']->update(['consumable' => true]);
        $this->assertSame([], $optionNames(['no_storage_location' => 1, 'consumable' => 'true']));
    }

    public function test_export_applies_the_filter(): void
    {
        $csv = $this->actingAs($this->user)
            ->get(route('locations.items.export', [$this->location, 'no_storage_location' => 1]))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Nowhere', $csv);
        $this->assertStringContainsString('Robot only', $csv);
        $this->assertStringNotContainsString('On bin', $csv);
        $this->assertStringNotContainsString('Freeform only', $csv);
    }

    public function test_without_the_filter_all_items_are_listed(): void
    {
        $this->assertCount(6, $this->namesFor('locations.items.index', ['hide_no_available' => 0]));
    }
}
