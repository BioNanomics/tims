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
        return DB::table('item_storage_location')
            ->join('items', 'items.id', '=', 'item_storage_location.item_id')
            ->join('storage_locations', 'storage_locations.id', '=', 'item_storage_location.storage_location_id')
            ->whereIn('item_storage_location.storage_location_id', $this->robotStorageLocationIds($robot))
            ->whereNull('items.deleted_at')
            ->where('items.quantity_split_by_location', true)
            ->where('item_storage_location.quantity', '>', 0)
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
     * @return Collection<int, array{id: int, name: string, path: string, total_quantity: int, total_cost: float, parts_without_cost: int}>
     */
    public function robots(Location $location): Collection
    {
        return $this->topLevelRobots($location)->map(function (StorageLocation $robot) {
            $summary = $this->summary($robot);

            return [
                'id' => $robot->id,
                'name' => $robot->name,
                'path' => $robot->path,
                'total_quantity' => $summary['total_quantity'],
                'total_cost' => $summary['total_cost'],
                'parts_without_cost' => $summary['parts_without_cost'],
            ];
        })->values();
    }

    /**
     * Robots that aren't nested under another robot.
     *
     * @return Collection<int, StorageLocation>
     */
    public function topLevelRobots(Location $location): Collection
    {
        $robots = StorageLocation::query()
            ->where('location_id', $location->id)
            ->robots()
            ->orderBy('path')
            ->get();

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
     * @return array<int, int>
     */
    private function robotStorageLocationIds(StorageLocation $robot): array
    {
        // Read the tree fresh: a cached `children` relation may predate nested locations.
        return StorageLocation::query()->findOrFail($robot->id)->getDescendantIds();
    }
}
