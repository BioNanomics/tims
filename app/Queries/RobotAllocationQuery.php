<?php

namespace App\Queries;

use App\Models\Location;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place that answers "what parts are on this robot, and what are they worth?".
 * Used by the robot parts page today and meant to be reused by a reporting module.
 *
 * A robot includes everything nested under it (e.g. "Robot A > Drivetrain"). Costs use
 * the item's current unit cost; stockMovements() gives the historical record, with the
 * unit cost captured at the time of each move.
 */
class RobotAllocationQuery
{
    /**
     * Parts currently on a robot: one row per item per storage location.
     *
     * @return Collection<int, array{item_id: int, item_name: string, sku: ?string, storage_location_id: int, storage_location_path: string, quantity: int, unit_cost: ?float, extended_cost: ?float}>
     */
    public function parts(StorageLocation $robot): Collection
    {
        return $this->partRowsQuery($this->robotStorageLocationIds($robot))
            ->orderBy('storage_locations.path')
            ->orderBy('items.name')
            ->get([
                'items.id as item_id',
                'items.name as item_name',
                'items.sku',
                'items.cost',
                'storage_locations.id as storage_location_id',
                'storage_locations.path as storage_location_path',
                'item_storage_location.quantity',
            ])
            ->map(function ($row) {
                $unitCost = $row->cost !== null ? (float) $row->cost : null;

                return [
                    'item_id' => (int) $row->item_id,
                    'item_name' => $row->item_name,
                    'sku' => $row->sku,
                    'storage_location_id' => (int) $row->storage_location_id,
                    'storage_location_path' => $row->storage_location_path,
                    'quantity' => (int) $row->quantity,
                    'unit_cost' => $unitCost,
                    'extended_cost' => $unitCost !== null ? round($unitCost * (int) $row->quantity, 2) : null,
                ];
            });
    }

    /**
     * Parts on a robot plus totals.
     *
     * @return array{parts: Collection, total_quantity: int, total_cost: float, parts_without_cost: int}
     */
    public function summary(StorageLocation $robot): array
    {
        $parts = $this->parts($robot);

        return [
            'parts' => $parts,
            'total_quantity' => (int) $parts->sum('quantity'),
            'total_cost' => round((float) $parts->sum(fn ($part) => $part['extended_cost'] ?? 0), 2),
            'parts_without_cost' => $parts->whereNull('unit_cost')->count(),
        ];
    }

    /**
     * Every robot for a team (top-level robots only; nested robot locations roll up into
     * them) with its totals.
     *
     * Two queries in all, however many robots there are: the team's robot locations (a
     * location nested under a robot is always a robot too, see StorageLocation::boot()),
     * and the parts on any of them. Each part row is rolled up to its top-level robot in
     * memory, with the same per-row cost rounding as summary().
     *
     * @return Collection<int, array{id: int, name: string, path: string, total_quantity: int, total_cost: float, parts_without_cost: int}>
     */
    public function robots(Location $location): Collection
    {
        $robotLocations = $this->robotLocations($location);
        $topLevelRobots = $this->rejectNestedRobots($robotLocations);

        // storage location id => id of the top-level robot it belongs to
        $parentIds = $robotLocations->pluck('parent_id', 'id');
        $topLevelIdFor = function (int $id) use ($parentIds): int {
            while (($parentId = $parentIds->get($id)) !== null && $parentIds->has($parentId)) {
                $id = $parentId;
            }

            return $id;
        };

        $totals = $topLevelRobots->mapWithKeys(fn (StorageLocation $robot) => [
            $robot->id => ['total_quantity' => 0, 'total_cost' => 0.0, 'parts_without_cost' => 0],
        ])->all();

        $rows = $robotLocations->isEmpty() ? collect() : $this->partRowsQuery($robotLocations->pluck('id')->all())
            ->get(['item_storage_location.storage_location_id', 'item_storage_location.quantity', 'items.cost']);

        foreach ($rows as $row) {
            $robotId = $topLevelIdFor((int) $row->storage_location_id);
            $quantity = (int) $row->quantity;

            $totals[$robotId]['total_quantity'] += $quantity;
            if ($row->cost === null) {
                $totals[$robotId]['parts_without_cost']++;
            } else {
                $totals[$robotId]['total_cost'] += round((float) $row->cost * $quantity, 2);
            }
        }

        return $topLevelRobots->map(fn (StorageLocation $robot) => [
            'id' => $robot->id,
            'name' => $robot->name,
            'path' => $robot->path,
            'total_quantity' => $totals[$robot->id]['total_quantity'],
            'total_cost' => round($totals[$robot->id]['total_cost'], 2),
            'parts_without_cost' => $totals[$robot->id]['parts_without_cost'],
        ])->values();
    }

    /**
     * Robots that aren't nested under another robot.
     *
     * @return Collection<int, StorageLocation>
     */
    public function topLevelRobots(Location $location): Collection
    {
        return $this->rejectNestedRobots($this->robotLocations($location));
    }

    /**
     * @return Collection<int, StorageLocation>
     */
    private function robotLocations(Location $location): Collection
    {
        return StorageLocation::query()
            ->where('location_id', $location->id)
            ->robots()
            ->orderBy('path')
            ->get();
    }

    /**
     * @param  Collection<int, StorageLocation>  $robots
     * @return Collection<int, StorageLocation>
     */
    private function rejectNestedRobots(Collection $robots): Collection
    {
        $robotIds = $robots->pluck('id');

        return $robots->reject(fn (StorageLocation $robot) => $robot->parent_id !== null && $robotIds->contains($robot->parent_id))->values();
    }

    /**
     * Stock movements into or out of a robot (including its nested locations), for
     * historical reporting: e.g. sum quantity * unit_cost of movements into the robot
     * over a season. Movements between two locations on the same robot are excluded.
     */
    public function stockMovements(StorageLocation $robot): Builder
    {
        $ids = $this->robotStorageLocationIds($robot);

        return StockMovement::query()
            ->touchingStorageLocations($ids)
            ->where(function ($q) use ($ids) {
                $q->whereNull('from_storage_location_id')
                    ->orWhereNull('to_storage_location_id')
                    ->orWhereNotIn('from_storage_location_id', $ids)
                    ->orWhereNotIn('to_storage_location_id', $ids);
            })
            ->orderBy('created_at');
    }

    /**
     * Item stock held at any of the given storage locations (one row per item per location).
     *
     * @param  array<int, int>  $storageLocationIds
     */
    private function partRowsQuery(array $storageLocationIds): \Illuminate\Database\Query\Builder
    {
        return DB::table('item_storage_location')
            ->join('items', 'items.id', '=', 'item_storage_location.item_id')
            ->join('storage_locations', 'storage_locations.id', '=', 'item_storage_location.storage_location_id')
            ->whereIn('item_storage_location.storage_location_id', $storageLocationIds)
            ->whereNull('items.deleted_at')
            ->where('items.quantity_split_by_location', true)
            ->where('item_storage_location.quantity', '>', 0);
    }

    /**
     * @return array<int, int>
     */
    private function robotStorageLocationIds(StorageLocation $robot): array
    {
        // Read the tree fresh: a cached `children` relation may predate nested locations.
        return StorageLocation::query()->findOrFail($robot->id)->getDescendantIds();
    }
}
