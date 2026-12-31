<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Models\TrustRelationship;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shopping list lines whose source is a trusted location's item instead of a vendor. They are
 * ordered with a transfer request rather than a purchase order.
 */
class TrustedShoppingListService
{
    /**
     * Set how many of a trusted location's item the team wants. 0 takes it off the list.
     */
    public function setQuantity(Location $location, Item $trustedItem, int $quantity, int $userId): void
    {
        $key = ['location_id' => $location->id, 'trusted_item_id' => $trustedItem->id];

        if ($quantity < 1) {
            ShoppingListItem::where($key)->delete();

            return;
        }

        $line = ShoppingListItem::firstOrCreate($key, [
            'trusted_location_id' => $trustedItem->location_id,
            'item_name' => $trustedItem->name,
            'quantity' => $quantity,
            'added_by' => $userId,
        ]);

        if (! $line->wasRecentlyCreated) {
            $line->update(['quantity' => $quantity]);
        }
    }

    /**
     * The selected lines to prefill a transfer request with. They must all come from one trusted
     * location that still has an active relationship with the team.
     *
     * @param  int[]  $ids
     * @return Collection<int, ShoppingListItem>
     *
     * @throws ValidationException
     */
    public function linesForTransfer(Location $location, array $ids): Collection
    {
        $lines = $location->shoppingListItems()->whereIn('id', $ids)->orderBy('id')->get();
        $sourceIds = $lines->pluck('trusted_location_id')->unique();

        if ($lines->isEmpty() || $sourceIds->count() !== 1 || $sourceIds->first() === null) {
            $this->fail('Select shopping list items from one trusted location to request a transfer.');
        }

        $source = Location::find($sourceIds->first());
        if (! $source || ! TrustRelationship::betweenLocations($location, $source)->active()->exists()) {
            $this->fail('Your team no longer has an active trust relationship with this location.');
        }

        return $lines;
    }

    /**
     * Take what a transfer requested off the list. A line keeps whatever wasn't requested, and
     * lines whose item isn't on the transfer are left alone. Call inside the transfer's transaction.
     *
     * @param  int[]  $ids
     * @param  array<int, int>  $quantitiesByItemId  Units requested, by source item id
     */
    public function removeRequested(Location $location, int $trustedLocationId, array $ids, array $quantitiesByItemId): void
    {
        $lines = $location->shoppingListItems()
            ->whereIn('id', $ids)
            ->where('trusted_location_id', $trustedLocationId)
            ->whereIn('trusted_item_id', array_keys($quantitiesByItemId))
            ->lockForUpdate()
            ->get();

        foreach ($lines as $line) {
            $remaining = $line->quantity - $quantitiesByItemId[$line->trusted_item_id];

            if ($remaining > 0) {
                $line->update(['quantity' => $remaining]);
            } else {
                $line->delete();
            }
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['shopping_list_items' => $message]);
    }
}
