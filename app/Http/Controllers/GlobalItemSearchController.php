<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GlobalItemSearchController extends Controller
{
    /**
     * Search for items across all locations the user has access to.
     * Includes items from user's own locations and trusted locations with browsing permission.
     */
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'query' => 'required|string|min:1|max:255',
        ]);

        $user = $request->user();
        $query = $request->input('query');

        // Get location IDs the user can access (their own locations)
        if ($user->isAdmin()) {
            $ownLocationIds = Location::pluck('id')->toArray();
        } else {
            $ownLocationIds = $user->locations()->pluck('locations.id')->toArray();
        }

        // Get trusted location IDs where browsing is allowed
        $trustedLocationIds = $this->getTrustedLocationIds($user, $ownLocationIds);

        // Combine all accessible location IDs
        $allLocationIds = array_unique(array_merge($ownLocationIds, $trustedLocationIds));

        if (empty($allLocationIds)) {
            return response()->json(['results' => []]);
        }

        // Search items across all accessible locations
        $items = Item::with(['location:id,name'])
            ->whereIn('location_id', $allLocationIds)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('sku', 'like', "%{$query}%")
                  ->orWhere('notes', 'like', "%{$query}%")
                  ->orWhereHas('vendors', function ($vq) use ($query) {
                      $vq->where('item_vendor.item_number', 'like', "%{$query}%")
                         ->orWhere('item_vendor.vendor_sku', 'like', "%{$query}%");
                  });
            })
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'location_id', 'name', 'sku', 'quantity_on_hand', 'consumable']);

        // Format results for the frontend
        $results = $items->map(function ($item) use ($ownLocationIds) {
            $isTrustedItem = !in_array($item->location_id, $ownLocationIds);

            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'consumable' => $item->consumable,
                'location_id' => $item->location_id,
                'location_name' => $item->location->name,
                'is_trusted_item' => $isTrustedItem,
            ];
        });

        return response()->json(['results' => $results]);
    }

    /**
     * Get location IDs from trusted relationships where browsing is allowed.
     */
    private function getTrustedLocationIds($user, array $userLocationIds): array
    {
        if (empty($userLocationIds)) {
            return [];
        }

        // Get locations where user is at least inventory_manager
        $managerLocationIds = $user->isAdmin()
            ? $userLocationIds
            : $user->locations()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->pluck('locations.id')
                ->toArray();

        if (empty($managerLocationIds)) {
            return [];
        }

        $trustedLocationIds = [];

        // Case 1: User's location is the requester, partner granted browsing
        $fromRequester = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->whereIn('requester_location_id', $managerLocationIds)
            ->where('requested_allow_inventory_browsing', true)
            ->pluck('requested_location_id')
            ->toArray();

        // Case 2: User's location is the requested, partner granted browsing
        $fromRequested = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->whereIn('requested_location_id', $managerLocationIds)
            ->where('requester_allow_inventory_browsing', true)
            ->pluck('requester_location_id')
            ->toArray();

        return array_unique(array_merge($fromRequester, $fromRequested));
    }
}

