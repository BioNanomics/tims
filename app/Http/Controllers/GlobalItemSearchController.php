<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GlobalItemSearchController extends Controller
{
    /**
     * Search for items across all locations the user has access to.
     */
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'query' => 'required|string|min:1|max:255',
        ]);

        $user = $request->user();
        $query = $request->input('query');

        // Get location IDs the user can access
        if ($user->isAdmin()) {
            $locationIds = Location::pluck('id')->toArray();
        } else {
            $locationIds = $user->locations()->pluck('locations.id')->toArray();
        }

        if (empty($locationIds)) {
            return response()->json(['results' => []]);
        }

        // Search items across all accessible locations
        $items = Item::with(['location:id,name'])
            ->whereIn('location_id', $locationIds)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('sku', 'like', "%{$query}%")
                  ->orWhere('notes', 'like', "%{$query}%")
                  ->orWhereHas('vendors', function ($vq) use ($query) {
                      $vq->where('item_vendor.item_number', 'like', "%{$query}%");
                  });
            })
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'location_id', 'name', 'sku', 'quantity_on_hand', 'consumable']);

        // Format results for the frontend
        $results = $items->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'consumable' => $item->consumable,
                'location_id' => $item->location_id,
                'location_name' => $item->location->name,
            ];
        });

        return response()->json(['results' => $results]);
    }
}

