<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\ProductScraperService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProductScraperController extends Controller
{
    /**
     * Scrape product information from a URL.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function scrape(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'required|url|max:2048',
            'location_id' => 'nullable|integer|exists:locations,id',
        ]);

        $url = $validated['url'];
        $user = Auth::user();

        // Get vendors from the specified location, or all user's locations if not specified
        $vendors = collect();

        if (isset($validated['location_id'])) {
            // Use the specific location provided
            $locationId = $validated['location_id'];

            // Verify user has access to this location (system admins have access to all locations)
            if (!$user->isAdmin() && !$user->locations()->where('locations.id', $locationId)->exists()) {
                return response()->json([
                    'success' => false,
                    'error' => 'You do not have access to this location.',
                ], 403);
            }

            // Get vendors for this specific location
            $vendors = Vendor::forLocation($locationId)->get();
        } else {
            // Fallback: Get vendors from all user's locations
            $locationIds = $user->locations()->pluck('locations.id')->toArray();

            // DEBUG: Log location check
            \Log::info('Product Scraper - Location check:', [
                'locationIds' => $locationIds,
                'isEmpty' => empty($locationIds),
                'isAdmin' => $user->isAdmin(),
                'shouldDeny' => empty($locationIds) && !$user->isAdmin(),
            ]);

            // If user has no locations and is not an admin, deny access
            if (empty($locationIds) && !$user->isAdmin()) {
                \Log::info('Product Scraper - Denying access: user has no locations');
                return response()->json([
                    'success' => false,
                    'error' => 'No vendors available. Please contact your administrator.',
                ], 403);
            }

            foreach ($locationIds as $locationId) {
                $locationVendors = Vendor::forLocation($locationId)->get();
                $vendors = $vendors->merge($locationVendors);
            }
        }

        // Remove duplicates (global vendors might appear multiple times)
        $vendors = $vendors->unique('id')->values();

        // DEBUG: Log all vendors found
        \Log::info('Product Scraper - All vendors found:', [
            'count' => $vendors->count(),
            'vendors' => $vendors->map(fn($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'website' => $v->website,
                'is_global' => $v->is_global,
                'location_id' => $v->location_id,
            ])->toArray()
        ]);

        // Filter to only vendors with websites configured (required for URL matching)
        $vendorsWithWebsites = $vendors->filter(function ($vendor) {
            return !empty($vendor->website);
        })->values()->all();

        // DEBUG: Log vendors with websites
        \Log::info('Product Scraper - Vendors with websites:', [
            'count' => count($vendorsWithWebsites),
            'vendors' => array_map(fn($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'website' => $v->website,
            ], $vendorsWithWebsites)
        ]);

        // If user has no vendors with websites, return a helpful error
        if (empty($vendorsWithWebsites)) {
            return response()->json([
                'success' => false,
                'error' => 'No vendors with websites configured. Please add vendor websites in the vendor settings to use this feature.',
            ], 422);
        }

        // Scrape the product
        $scraperService = new ProductScraperService();
        $result = $scraperService->scrapeProduct($url, $vendorsWithWebsites);

        // Return appropriate status code based on result
        if ($result['success']) {
            return response()->json($result, 200);
        } else {
            // Return 422 for validation errors, 500 for other errors
            $statusCode = str_contains($result['error'], 'does not match') ? 422 : 500;
            return response()->json($result, $statusCode);
        }
    }
}

