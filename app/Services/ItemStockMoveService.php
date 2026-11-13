<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service for moving item quantity between two storage locations belonging
 * to the same item (e.g. Backstock -> Pit, or Backstock -> Robot A). This is the
 * single mechanism used both by the explicit "Move Quantity" action and by check-in
 * when an item is returned to a different storage location than it was checked out
 * from.
 *
 * A move always conserves quantity_on_hand. Moving stock onto a robot location
 * deploys it: it stays on hand but is no longer available (see
 * Item::getDeployedQuantityAttribute()); moving it off a robot makes it available again.
 * Each move is recorded as a StockMovement (with the item's current unit cost) and in
 * the item's history.
 */
class ItemStockMoveService
{
    /**
     * Move a quantity of an item from one storage location to another.
     *
     * @throws ValidationException if the locations are the same, don't belong to the
     *                             item's team, or the source location doesn't have enough
     *                             quantity that isn't checked out.
     */
    public function moveQuantity(
        Item $item,
        StorageLocation $from,
        StorageLocation $to,
        int $quantity,
        ?User $user = null,
        ?string $reason = null
    ): void {
        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantity to move must be at least 1.',
            ]);
        }

        if ($from->id === $to->id) {
            throw ValidationException::withMessages([
                'to_storage_location_id' => 'Cannot move quantity to the same storage location.',
            ]);
        }

        if ($from->location_id !== $item->location_id || $to->location_id !== $item->location_id) {
            throw ValidationException::withMessages([
                'to_storage_location_id' => 'Storage locations must belong to the item\'s team.',
            ]);
        }

        if (! $item->quantity_split_by_location) {
            throw ValidationException::withMessages([
                'quantity' => 'This item does not track quantity per storage location.',
            ]);
        }

        DB::transaction(function () use ($item, $from, $to, $quantity, $user, $reason) {
            // Lock the item row to serialize concurrent moves/adjustments for this item.
            $item->newQuery()->where('id', $item->id)->lockForUpdate()->first();

            $fromPivot = DB::table('item_storage_location')
                ->where('item_id', $item->id)
                ->where('storage_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            // Stock checked out from a location is still counted there until it's returned,
            // so it can't be moved away (check-in marks the checkout returned before moving).
            // Nor can stock that a pending outgoing transfer will take from this location.
            $movableAtFrom = ($fromPivot->quantity ?? 0)
                - $item->checkedOutQuantityAt($from)
                - $item->pendingTransferQuantityAt($from);

            if ($quantity > $movableAtFrom) {
                $movable = max(0, $movableAtFrom);
                throw ValidationException::withMessages([
                    'quantity' => "Cannot move {$quantity}; only {$movable} available to move at {$from->path}.",
                ]);
            }

            // Deploying stock onto a robot takes it out of what's available, so it also can't
            // use stock reserved item-wide (e.g. a pending transfer line with no "Take from"
            // location). Same check as putOnRobot(). Read fresh: relations may be stale.
            if ($to->isRobot() && ! $from->isRobot()) {
                $available = $item->fresh()->available_quantity;
                if ($quantity > $available) {
                    $available = max(0, $available);
                    throw ValidationException::withMessages([
                        'quantity' => "Cannot put {$quantity} on {$to->path}; only {$available} of {$item->name} available.",
                    ]);
                }
            }

            $item->incrementPivotQuantity($from->id, -$quantity);
            $item->incrementPivotQuantity($to->id, $quantity);

            $reason ??= "Moved {$quantity} from {$from->path} to {$to->path}";

            $item->recordStockMovement($from->id, $to->id, $quantity, StockMovement::TYPE_MOVE, $reason, $user);

            ItemHistory::log(
                $item,
                'location_transfer',
                $user,
                0,
                $reason,
                [
                    'from_storage_location_id' => $from->id,
                    'from_storage_location_path' => $from->path,
                    'from_is_robot' => $from->isRobot(),
                    'to_storage_location_id' => $to->id,
                    'to_storage_location_path' => $to->path,
                    'to_is_robot' => $to->isRobot(),
                    'quantity_moved' => $quantity,
                ]
            );
        });

        $item->refresh();
        $item->unsetRelation('storageLocations');
        $item->queueLowStockCheck();
    }

    /**
     * Put stock on a robot: the quick path regular members use when they mount a part.
     * The robot doesn't need to be one of the item's storage locations yet, and an item
     * with a single total starts tracking quantity per storage location.
     *
     * Where the stock comes from:
     * - $from when given (must be a non-robot location; for an item already tracked per
     *   location, one of its own);
     * - otherwise, for an item tracked per location, its non-robot location with the most
     *   available that can cover $quantity;
     * - otherwise, for a single-total item, its only non-robot storage location.
     *
     * @throws ValidationException
     */
    public function putOnRobot(
        Item $item,
        StorageLocation $robot,
        int $quantity,
        ?StorageLocation $from = null,
        ?User $user = null,
        ?string $reason = null
    ): void {
        if (! $robot->isRobot() || $robot->location_id !== $item->location_id) {
            throw ValidationException::withMessages([
                'robot_storage_location_id' => 'Choose one of your team\'s robots.',
            ]);
        }

        if ($from !== null && ($from->isRobot() || $from->location_id !== $item->location_id)) {
            throw ValidationException::withMessages([
                'from_storage_location_id' => 'Choose one of your team\'s storage locations (not a robot).',
            ]);
        }

        if ($quantity < 1) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be at least 1.']);
        }

        if ($quantity > $item->available_quantity) {
            $available = max(0, $item->available_quantity);
            throw ValidationException::withMessages([
                'quantity' => "Only {$available} of {$item->name} available.",
            ]);
        }

        // One transaction: if the move fails, the item isn't left half-converted.
        DB::transaction(function () use ($item, $robot, $quantity, $from, $user, $reason) {
            if (! $item->quantity_split_by_location) {
                $from = $this->startTrackingPerLocation($item, $from, $user);
            } elseif ($from === null) {
                $from = $this->fullestSourceFor($item, $quantity);
            } elseif (! $item->storageLocations->contains('id', $from->id)) {
                throw ValidationException::withMessages([
                    'from_storage_location_id' => "Choose one of {$item->name}'s storage locations.",
                ]);
            }

            $this->moveQuantity($item, $from, $robot, $quantity, $user, $reason ?? "Put {$quantity} on {$robot->path}");
        });
    }

    /**
     * Switch a single-total item to tracking quantity per storage location, counting all of
     * its current stock at $home (default: its only non-robot storage location).
     *
     * @throws ValidationException when there's no single obvious home location
     */
    private function startTrackingPerLocation(Item $item, ?StorageLocation $home, ?User $user): StorageLocation
    {
        if ($home === null) {
            $spareLocations = $item->storageLocations->reject(fn (StorageLocation $location) => $location->isRobot());
            if ($spareLocations->count() !== 1) {
                throw ValidationException::withMessages([
                    'from_storage_location_id' => "Choose where the {$item->name} is coming from.",
                ]);
            }
            $home = $spareLocations->first();
        }

        $before = $item->pivotQuantities();

        DB::table('item_storage_location')
            ->where('item_id', $item->id)
            ->update(['quantity' => 0, 'updated_at' => now()]);
        $item->storageLocations()->syncWithoutDetaching([$home->id]);
        DB::table('item_storage_location')
            ->where('item_id', $item->id)
            ->where('storage_location_id', $home->id)
            ->update(['quantity' => $item->quantity_on_hand, 'updated_at' => now()]);

        $item->update(['quantity_split_by_location' => true]);
        $item->unsetRelation('storageLocations');
        $item->assignUnlocatedCheckoutsTo($home);

        ItemHistory::log(
            $item,
            'updated',
            $user,
            0,
            "Now tracking quantity per storage location: {$item->quantity_on_hand} at {$home->path}",
            [
                'quantity_split_by_location' => true,
                'storage_location_id' => $home->id,
                'previous_location_quantities' => $before,
            ]
        );

        return $home;
    }

    /**
     * The item's non-robot location with the most available that can cover $quantity.
     *
     * @throws ValidationException when no single location has enough
     */
    private function fullestSourceFor(Item $item, int $quantity): StorageLocation
    {
        $source = $item->storageLocations
            ->reject(fn (StorageLocation $location) => $location->isRobot())
            ->sortByDesc(fn (StorageLocation $location) => $item->availableQuantityAt($location))
            ->first();

        if ($source === null || $item->availableQuantityAt($source) < $quantity) {
            throw ValidationException::withMessages([
                'from_storage_location_id' => "No single location has {$quantity} of {$item->name} available. Choose where it's coming from.",
            ]);
        }

        return $source;
    }

    /**
     * Take stock off a robot: the counterpart to putOnRobot(), also open to every member.
     *
     * - Back to storage ($discard false): moved to $to, or to the item's fullest non-robot
     *   location when not given. $to can be any of the team's non-robot locations (it's
     *   added to the item's locations if needed). The stock becomes available again.
     * - Broken or used up ($discard true): removed from the robot and from inventory.
     *
     * @throws ValidationException
     */
    public function takeOffRobot(
        Item $item,
        StorageLocation $robot,
        int $quantity,
        bool $discard = false,
        ?StorageLocation $to = null,
        ?User $user = null,
        ?string $reason = null
    ): void {
        $onRobot = $item->quantity_split_by_location ? $item->quantityAt($robot) : 0;

        if (! $robot->isRobot() || $robot->location_id !== $item->location_id || $onRobot < 1) {
            throw ValidationException::withMessages([
                'robot_storage_location_id' => "Choose a robot that has {$item->name} on it.",
            ]);
        }

        if ($quantity < 1 || $quantity > $onRobot) {
            throw ValidationException::withMessages([
                'quantity' => "Only {$onRobot} of {$item->name} on {$robot->path}.",
            ]);
        }

        if ($discard) {
            DB::transaction(function () use ($item, $robot, $quantity, $user, $reason) {
                $reason ??= "Taken off {$robot->path}: broken or used up";
                $item->adjustLocationQuantity($robot, -$quantity, $reason);

                ItemHistory::log($item, 'stock_adjustment', $user, -$quantity, $reason, [
                    'storage_location_id' => $robot->id,
                    'storage_location_path' => $robot->path,
                    'amount' => -$quantity,
                    'removed_from_robot' => true,
                ]);
            });

            return;
        }

        if ($to !== null && ($to->isRobot() || $to->location_id !== $item->location_id)) {
            throw ValidationException::withMessages([
                'to_storage_location_id' => 'Choose one of your team\'s storage locations (not a robot).',
            ]);
        }

        $to ??= $item->defaultReceivingStorageLocation();

        if ($to === null) {
            throw ValidationException::withMessages([
                'to_storage_location_id' => "Choose where to put the {$item->name}.",
            ]);
        }

        $this->moveQuantity($item, $robot, $to, $quantity, $user, $reason ?? "Took {$quantity} off {$robot->path}");
    }
}
