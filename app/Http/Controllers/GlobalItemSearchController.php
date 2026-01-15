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

        // Split search query into words for fuzzy matching
        $searchWords = $this->normalizeAndSplitSearchQuery($query);

        // Search items across all accessible locations with fuzzy matching
        $items = Item::with(['location:id,name'])
            ->whereIn('location_id', $allLocationIds);

        if (!empty($searchWords)) {
            $items->where(function ($q) use ($searchWords) {
                // For each word, it must appear in at least one of the searchable fields
                // Note: We use LOWER() for case-insensitive matching across all databases
                foreach ($searchWords as $word) {
                    $q->where(function ($subQ) use ($word) {
                        $subQ->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"])
                             ->orWhereRaw('LOWER(sku) LIKE ?', ["%{$word}%"])
                             ->orWhereRaw('LOWER(notes) LIKE ?', ["%{$word}%"])
                             ->orWhereHas('vendors', function ($vq) use ($word) {
                                 $vq->whereRaw('LOWER(item_vendor.item_number) LIKE ?', ["%{$word}%"])
                                    ->orWhereRaw('LOWER(item_vendor.vendor_sku) LIKE ?', ["%{$word}%"]);
                             });
                    });
                }
            });
        }

        $items = $items->orderBy('name')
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

    /**
     * Normalize and split a search query into individual words for fuzzy matching.
     * Removes special characters and splits on whitespace.
     *
     * @param string $query The raw search query
     * @return array Array of normalized search words
     */
    private function normalizeAndSplitSearchQuery(string $query): array
    {
        // Normalize the query:
        // 1. Convert to lowercase for case-insensitive matching
        $normalized = mb_strtolower($query, 'UTF-8');

        // 2. Replace common special characters with spaces or remove them
        // This helps match items like '1" 120° Gusset' when searching for '120 gusset'
        $specialChars = ['"', "\u{201C}", "\u{201D}", '°', "'", '`', "\u{2018}", "\u{2019}"];
        $normalized = str_replace($specialChars, ' ', $normalized);

        // 3. Remove other non-alphanumeric characters except spaces and hyphens
        $normalized = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $normalized);

        // 4. Split on whitespace and filter out empty strings
        $words = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);

        // 5. Filter out very short words (single characters) unless they're numbers
        $words = array_filter($words, function ($word) {
            return strlen($word) > 1 || is_numeric($word);
        });

        return array_values($words);
    }
}

