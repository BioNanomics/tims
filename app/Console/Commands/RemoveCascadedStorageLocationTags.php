<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-off repair for issue #320. From January to November 2026 the item form ticked every
 * parent of a picked bin as well (e.g. Inventory Cage + White Toolbox + B3). Since stock is
 * tracked per storage location, 2+ tagged locations means "split", so those unsplit items
 * look split to the edit form, which zeroed their quantity on save.
 *
 * For each unsplit item tagged at 2+ locations this removes every tag that is a parent of
 * another tag on the same item. Stock is untouched: an unsplit item's per-location
 * quantities are 0 and its stock lives in quantity_on_hand alone. Storage location filters
 * are unaffected because they already include sub-locations.
 */
class RemoveCascadedStorageLocationTags extends Command
{
    protected $signature = 'items:remove-cascaded-storage-tags
                            {--location=* : Only these location ids (default: all locations)}
                            {--apply : Make the changes (default is a dry run)}';

    protected $description = 'Remove parent storage location tags left on unsplit items by the old item form (#320)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Applying changes.' : 'Dry run: nothing will be changed. Pass --apply to make the changes.');

        $locations = Location::query()
            ->when($this->option('location'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('name')
            ->get();

        $totals = ['fixed' => 0, 'review' => 0];

        foreach ($locations as $location) {
            $result = $this->repairLocation($location, $apply);
            if ($result === null) {
                return self::FAILURE;
            }
            $totals['fixed'] += $result['fixed'];
            $totals['review'] += $result['review'];
        }

        $this->newLine();
        $this->info(($apply ? 'Fixed' : 'Would fix')." {$totals['fixed']} item(s); {$totals['review']} need manual review.");

        return self::SUCCESS;
    }

    /**
     * @return array{fixed: int, review: int}|null Null if the safety check failed (rolled back)
     */
    private function repairLocation(Location $location, bool $apply): ?array
    {
        $storageLocations = StorageLocation::where('location_id', $location->id)->get(['id', 'parent_id', 'name', 'path', 'type'])->keyBy('id');

        $items = Item::where('location_id', $location->id)
            ->where('quantity_split_by_location', false)
            ->has('storageLocations', '>=', 2)
            ->with('storageLocations:id')
            ->orderBy('name')
            ->get();

        if ($items->isEmpty()) {
            return ['fixed' => 0, 'review' => 0];
        }

        $this->newLine();
        $this->line("<options=bold>{$location->name}</> (#{$location->id}): {$items->count()} unsplit item(s) tagged at 2+ locations");

        $fixes = [];
        $review = 0;

        foreach ($items as $item) {
            $tagged = $item->storageLocations->pluck('id')->all();
            $ancestors = array_values(array_filter($tagged, fn ($id) => $this->isAncestorOfAny($id, $tagged, $storageLocations)));
            $remaining = array_values(array_diff($tagged, $ancestors));

            $reason = match (true) {
                $ancestors === [] => 'its locations are not parents of each other',
                count($remaining) !== 1 => 'it is still tagged at '.count($remaining).' locations after removing parents',
                ($storageLocations[$remaining[0]]->type ?? null) === StorageLocation::TYPE_ROBOT => 'its remaining location is a robot',
                $this->hasNonZeroPivot($item, $ancestors) => 'a parent tag has a per-location quantity',
                $this->isReferenced($item, $ancestors) => 'a checkout or transfer refers to a parent tag',
                default => null,
            };

            $paths = fn (array $ids) => collect($ids)->map(fn ($id) => $storageLocations[$id]->path ?? "#{$id}")->implode(', ');

            if ($reason !== null) {
                $review++;
                $this->warn("  review  #{$item->id} {$item->name}: {$reason} [{$paths($tagged)}]");

                continue;
            }

            $fixes[] = [$item, $ancestors, $remaining[0]];
            $this->line("  fix     #{$item->id} {$item->name} (qty {$item->quantity_on_hand}): keep {$paths($remaining)}, remove {$paths($ancestors)}");
        }

        if (! $apply || $fixes === []) {
            return ['fixed' => count($fixes), 'review' => $review];
        }

        $before = $this->snapshot($location, $storageLocations);

        // Thrown (and caught) only for a snapshot mismatch, so real database errors still
        // propagate with their own message; the transaction rolls back either way.
        $mismatch = new \RuntimeException('Storage location repair changed quantities or filter results');

        try {
            DB::transaction(function () use ($fixes, $storageLocations, $location, $before, $mismatch) {
                foreach ($fixes as [$item, $ancestors, $kept]) {
                    $item->storageLocations()->detach($ancestors);
                    $item->unsetRelation('storageLocations');

                    ItemHistory::log(
                        $item,
                        'updated',
                        null,
                        null,
                        'Removed parent storage location tags left by the old item form: '
                            .collect($ancestors)->map(fn ($id) => $storageLocations[$id]->path)->implode(', ')
                            .". Still stored in {$storageLocations[$kept]->path}.",
                        ['removed_storage_location_ids' => $ancestors, 'kept_storage_location_id' => $kept]
                    );
                }

                if ($this->snapshot($location, $storageLocations) !== $before) {
                    throw $mismatch;
                }
            });
        } catch (\RuntimeException $e) {
            if ($e !== $mismatch) {
                throw $e;
            }

            $this->error("  Safety check failed for {$location->name}: quantities or filter results changed. Rolled back.");

            return null;
        }

        $this->info('  Applied. Item quantities and storage location filter results are unchanged.');

        return ['fixed' => count($fixes), 'review' => $review];
    }

    private function isAncestorOfAny(int $id, array $tagged, Collection $storageLocations): bool
    {
        foreach ($tagged as $other) {
            $parentId = $storageLocations[$other]->parent_id ?? null;
            while ($parentId !== null) {
                if ((int) $parentId === $id) {
                    return true;
                }
                $parentId = $storageLocations[$parentId]->parent_id ?? null;
            }
        }

        return false;
    }

    private function hasNonZeroPivot(Item $item, array $storageLocationIds): bool
    {
        return DB::table('item_storage_location')
            ->where('item_id', $item->id)
            ->whereIn('storage_location_id', $storageLocationIds)
            ->where('quantity', '!=', 0)
            ->exists();
    }

    private function isReferenced(Item $item, array $storageLocationIds): bool
    {
        return DB::table('item_checkouts')
            ->where('item_id', $item->id)
            ->whereIn('storage_location_id', $storageLocationIds)
            ->exists()
            || DB::table('transfer_items')
                ->where('source_item_id', $item->id)
                ->whereIn('source_storage_location_id', $storageLocationIds)
                ->exists();
    }

    /**
     * Total stock at the location, and for each storage location the ids of the items its
     * filter (with sub-locations) returns. Must be identical before and after the repair.
     */
    private function snapshot(Location $location, Collection $storageLocations): array
    {
        $filters = [];
        foreach ($storageLocations->keys() as $id) {
            $ids = $this->withDescendants($id, $storageLocations);
            $filters[$id] = DB::table('item_storage_location')
                ->join('items', 'items.id', '=', 'item_storage_location.item_id')
                ->where('items.location_id', $location->id)
                ->whereNull('items.deleted_at')
                ->whereIn('item_storage_location.storage_location_id', $ids)
                ->distinct()
                ->orderBy('item_id')
                ->pluck('item_id')
                ->all();
        }

        return [
            'quantity' => (int) Item::where('location_id', $location->id)->sum('quantity_on_hand'),
            'filters' => $filters,
        ];
    }

    private function withDescendants(int $id, Collection $storageLocations): array
    {
        $ids = [$id];
        foreach ($storageLocations as $storageLocation) {
            if ((int) $storageLocation->parent_id === $id) {
                $ids = array_merge($ids, $this->withDescendants($storageLocation->id, $storageLocations));
            }
        }

        return $ids;
    }
}
