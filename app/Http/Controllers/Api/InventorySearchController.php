<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class InventorySearchController extends Controller
{
    /**
     * Search inventory items by SKU or name with relevance scoring.
     */
    public function search(Request $request)
    {
        $request->validate([
            'q' => 'required|string|min:2',
            'location_id' => 'required|exists:locations,id',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $query = $request->input('q');
        $locationId = $request->input('location_id');
        $limit = $request->input('limit', 10);

        // Only members of the location (or global admins) may search its inventory
        $location = Location::findOrFail($locationId);
        if (Gate::denies('view', $location)) {
            abort(403, 'You can only search inventory at your own locations.');
        }

        // Calculate relevance score using CASE statements
        // Higher scores = better matches
        $items = Item::where('location_id', $locationId)
            ->selectRaw('items.*, (
                CASE
                    WHEN LOWER(sku) = LOWER(?) THEN 100
                    WHEN LOWER(name) = LOWER(?) THEN 95
                    WHEN LOWER(sku) LIKE ? THEN 80
                    WHEN LOWER(name) LIKE ? THEN 75
                    WHEN LOWER(sku) LIKE ? THEN 60
                    WHEN LOWER(name) LIKE ? THEN 55
                    WHEN LOWER(notes) LIKE ? THEN 30
                    ELSE 0
                END
            ) as relevance_score', [
                $query,                    // Exact SKU match
                $query,                    // Exact name match
                strtolower($query) . '%',  // SKU starts with query
                strtolower($query) . '%',  // Name starts with query
                '%' . strtolower($query) . '%',  // SKU contains query
                '%' . strtolower($query) . '%',  // Name contains query
                '%' . strtolower($query) . '%',  // Notes contains query
            ])
            ->where(function ($q) use ($query) {
                // Only include items that match in at least one field
                $q->where('sku', 'LIKE', "%{$query}%")
                  ->orWhere('name', 'LIKE', "%{$query}%")
                  ->orWhere('notes', 'LIKE', "%{$query}%")
                  ->orWhereHas('vendors', function ($vendorQuery) use ($query) {
                      $vendorQuery->where('item_number', 'LIKE', "%{$query}%")
                                  ->orWhere('vendor_sku', 'LIKE', "%{$query}%");
                  });
            })
            ->with(['vendors' => function ($q) {
                $q->wherePivot('preference', 1);
            }])
            ->orderByRaw('relevance_score DESC')
            ->limit($limit * 3) // Get more results for filtering
            ->get();

        // Filter results by word match quality
        $filteredItems = $this->filterByWordMatch($items, $query, $limit);

        $results = $filteredItems->map(function ($item) {
            $preferredVendor = $item->vendors->first();

            return [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'description' => $item->notes,
                'vendor_id' => $preferredVendor?->id,
                'vendor_name' => $preferredVendor?->name,
                'vendor_sku' => $preferredVendor?->pivot->vendor_sku,
                'product_url' => $preferredVendor?->pivot->product_link,
                'cost' => $item->cost,
                'relevance_score' => $item->relevance_score ?? 0,
                'word_match_score' => $item->word_match_score ?? 0,
            ];
        });

        return response()->json([
            'items' => $results,
        ]);
    }

    /**
     * Filter items by word match quality.
     * Requires that a significant percentage of query words match the item.
     */
    private function filterByWordMatch($items, string $query, int $limit)
    {
        // Split query into significant words (preserve hyphens - they're important in product IDs)
        // Only split on spaces and commas, NOT on hyphens or slashes
        $stopWords = ['x', 'and', 'or', 'the', 'a', 'an', 'of', 'in', 'to', 'for', 'with'];
        $queryWords = preg_split('/[\s,]+/', strtolower($query));
        $queryWords = array_filter($queryWords, function ($word) use ($stopWords) {
            return strlen($word) > 0 && !in_array($word, $stopWords);
        });

        if (empty($queryWords)) {
            return $items->take($limit);
        }

        // Calculate word match score for each item
        $scoredItems = $items->map(function ($item) use ($queryWords, $query) {
            // Combine all searchable text
            $searchableText = strtolower(implode(' ', [
                $item->sku ?? '',
                $item->name ?? '',
                $item->notes ?? '',
            ]));

            // Count how many query words appear in the searchable text
            $matchedWords = 0;
            $exactMatches = 0;

            foreach ($queryWords as $word) {
                // Check for exact word match (with word boundaries)
                if (preg_match('/\b' . preg_quote($word, '/') . '\b/', $searchableText)) {
                    $matchedWords++;
                    $exactMatches++;
                }
                // Fallback to substring match for partial matches
                elseif (strpos($searchableText, $word) !== false) {
                    $matchedWords += 0.5; // Partial credit for substring matches
                }
            }

            // Calculate match percentage
            $wordMatchPercentage = count($queryWords) > 0
                ? ($matchedWords / count($queryWords)) * 100
                : 0;

            // Bonus for exact query match
            if (stripos($searchableText, strtolower($query)) !== false) {
                $wordMatchPercentage += 20;
            }

            $item->word_match_score = min(100, $wordMatchPercentage);
            $item->exact_word_matches = $exactMatches;
            $item->combined_score = ($item->relevance_score ?? 0) + $item->word_match_score;

            return $item;
        });

        // Filter: require at least 70% of words to match, OR high relevance score (exact/starts-with match)
        $filtered = $scoredItems->filter(function ($item) {
            return $item->word_match_score >= 70 || ($item->relevance_score ?? 0) >= 95;
        });

        // Sort by combined score and take top results
        return $filtered->sortByDesc('combined_score')->take($limit);
    }

    /**
     * Find an inventory item by exact SKU match.
     */
    public function findBySku(Request $request)
    {
        $request->validate([
            'sku' => 'required|string',
            'location_id' => 'required|exists:locations,id',
        ]);

        $sku = $request->input('sku');
        $locationId = $request->input('location_id');

        // Only members of the location (or global admins) may look up its items
        $location = Location::findOrFail($locationId);
        if (Gate::denies('view', $location)) {
            abort(403, 'You can only look up items at your own locations.');
        }

        $item = Item::where('location_id', $locationId)
            ->where('sku', $sku)
            ->with(['vendors' => function ($q) {
                $q->wherePivot('preference', 1);
            }])
            ->first();

        if (!$item) {
            return response()->json([
                'item' => null,
            ]);
        }

        $preferredVendor = $item->vendors->first();

        return response()->json([
            'item' => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'description' => $item->notes,
                'vendor_id' => $preferredVendor?->id,
                'vendor_name' => $preferredVendor?->name,
                'vendor_sku' => $preferredVendor?->pivot->vendor_sku,
                'product_url' => $preferredVendor?->pivot->product_link,
                'cost' => $item->cost,
            ],
        ]);
    }
}

