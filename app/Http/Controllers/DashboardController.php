<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\Transfer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $isGlobalAdmin = $user->isAdmin();

        // Get locations - global admins see all, regular users see their own
        if ($isGlobalAdmin) {
            $locations = Location::withCount('items')
                ->orderBy('name')
                ->get()
                ->map(function ($location) use ($user) {
                    $pivot = $location->users()->where('user_id', $user->id)->first()?->pivot;
                    $isMember = $pivot !== null;
                    $location->pivot = (object) [
                        'role' => $location->getUserRole($user) ?? 'admin',
                        'is_favorite' => $pivot?->is_favorite ?? false,
                        'is_member' => $isMember,
                    ];
                    return $location;
                })
                ->sortBy([
                    fn ($a, $b) => $b->pivot->is_favorite <=> $a->pivot->is_favorite, // Favorites first
                    fn ($a, $b) => strcasecmp($a->name, $b->name), // Then alphabetically
                ])
                ->values();
        } else {
            $locations = $user->activeLocations()
                ->withCount('items')
                ->withPivot('role', 'is_favorite')
                ->orderByRaw('location_user.is_favorite DESC, locations.name ASC')
                ->get()
                ->map(function ($location) {
                    // Regular users are always members of their locations
                    $location->pivot->is_member = true;
                    return $location;
                });
        }

        $locationIds = $locations->pluck('id');

        // Get location IDs where user is inventory manager or admin (for overdue checkouts from managed locations)
        $managedLocationIds = $isGlobalAdmin
            ? $locationIds
            : $user->activeLocations()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->pluck('locations.id');

        $isManager = $managedLocationIds->isNotEmpty();

        // Get item IDs for user's locations
        $itemIds = Item::whereIn('location_id', $locationIds)->pluck('id');

        // Quick stats
        $stats = [
            'total_locations' => $locations->count(),
            'total_items' => Item::whereIn('location_id', $locationIds)->count(),
            'low_stock_items' => Item::whereIn('location_id', $locationIds)
                ->lowStock()
                ->count(),
            'active_checkouts' => ItemCheckout::whereIn('item_id', $itemIds)
                ->whereNull('returned_at')
                ->count(),
            'pending_transfers' => Transfer::where(function ($q) use ($locationIds) {
                $q->whereIn('source_location_id', $locationIds)
                    ->orWhereIn('destination_location_id', $locationIds);
            })->where('status', 'pending')->count(),
        ];

        // Recent activity - last 5 checkouts
        $recentCheckouts = ItemCheckout::with(['item.location', 'user'])
            ->whereIn('item_id', $itemIds)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn ($checkout) => [
                'id' => $checkout->id,
                'item_id' => $checkout->item_id,
                'location_id' => $checkout->item->location_id,
                'item_name' => $checkout->item->name,
                'user_name' => $checkout->user->name,
                'location_name' => $checkout->item->location->name,
                'checked_out_at' => $checkout->checked_out_at,
                'checked_in_at' => $checkout->returned_at,
                'is_overdue' => $checkout->returned_at === null &&
                    $checkout->expected_return_at &&
                    $checkout->expected_return_at < now(),
            ]);

        // Pending transfers for user's locations
        $pendingTransfers = Transfer::with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem', 'requestedBy'])
            ->where(function ($q) use ($locationIds) {
                $q->whereIn('source_location_id', $locationIds)
                    ->orWhereIn('destination_location_id', $locationIds);
            })
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(function ($transfer) {
                // Get the first transfer item for display purposes
                $firstItem = $transfer->transferItems->first();
                $itemName = $firstItem?->sourceItem?->name ?? 'Unknown Item';
                $quantity = $firstItem?->quantity ?? 0;

                // If there are multiple items, indicate that
                $itemCount = $transfer->transferItems->count();
                if ($itemCount > 1) {
                    $itemName .= " (+".($itemCount - 1)." more)";
                    $quantity = $transfer->transferItems->sum('quantity');
                }

                return [
                    'id' => $transfer->id,
                    'item_name' => $itemName,
                    'quantity' => $quantity,
                    'source_location_id' => $transfer->source_location_id,
                    'destination_location_id' => $transfer->destination_location_id,
                    'source_location' => $transfer->sourceLocation?->name ?? 'Awaiting pairing',
                    'destination_location' => $transfer->destinationLocation?->name ?? 'Awaiting pairing',
                    'requested_by' => $transfer->requestedBy->name,
                    'created_at' => $transfer->created_at,
                    'type' => $transfer->transfer_type,
                ];
            });

        // Low stock items
        $lowStockItems = Item::with(['location', 'storageLocations', 'activeCheckouts'])
            ->whereIn('location_id', $locationIds)
            ->lowStock()
            ->orderBy('quantity_on_hand')
            ->limit(100)
            ->get()
            ->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'reorder_point' => $item->isBelowItemThreshold() ? $item->restock_threshold : null,
                'low_storage_locations' => $item->lowStockLocations()->map(fn ($storageLocation) => [
                    'id' => $storageLocation->id,
                    'path' => $storageLocation->path,
                    'quantity' => $item->lowStockQuantityAt($storageLocation),
                    'restock_threshold' => (int) $storageLocation->pivot->restock_threshold,
                ]),
                'location_id' => $item->location_id,
                'location_name' => $item->location->name,
            ]);

        // Unread notifications count
        $unreadNotifications = $user->unreadNotifications()->count();

        // Overdue checkouts data (only for inventory managers and admins)
        $myOverdueCheckouts = [];
        $locationOverdueCheckouts = [];

        if ($isManager) {
            // User's own overdue checkouts
            $myOverdueCheckouts = ItemCheckout::with(['item.location'])
                ->where('user_id', $user->id)
                ->overdue()
                ->orderBy('expected_return_at')
                ->limit(5)
                ->get()
                ->map(fn ($checkout) => [
                    'id' => $checkout->id,
                    'item_id' => $checkout->item_id,
                    'item_name' => $checkout->item->name,
                    'location_id' => $checkout->item->location_id,
                    'location_name' => $checkout->item->location->name,
                    'quantity' => $checkout->quantity,
                    'expected_return_at' => $checkout->expected_return_at,
                    'days_overdue' => (int) abs(now()->diffInDays($checkout->expected_return_at)),
                ]);

            // Overdue checkouts from managed locations (excluding user's own)
            $managedItemIds = Item::whereIn('location_id', $managedLocationIds)->pluck('id');

            $locationOverdueCheckouts = ItemCheckout::with(['item.location', 'user'])
                ->whereIn('item_id', $managedItemIds)
                ->where('user_id', '!=', $user->id)
                ->overdue()
                ->orderBy('expected_return_at')
                ->limit(5)
                ->get()
                ->map(fn ($checkout) => [
                    'id' => $checkout->id,
                    'item_id' => $checkout->item_id,
                    'item_name' => $checkout->item->name,
                    'user_name' => $checkout->user->name,
                    'location_id' => $checkout->item->location_id,
                    'location_name' => $checkout->item->location->name,
                    'quantity' => $checkout->quantity,
                    'expected_return_at' => $checkout->expected_return_at,
                    'days_overdue' => (int) abs(now()->diffInDays($checkout->expected_return_at)),
                ]);
        }

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'dashboardLocations' => $locations,
            'recentCheckouts' => $recentCheckouts,
            'pendingTransfers' => $pendingTransfers,
            'lowStockItems' => $lowStockItems,
            'unreadNotifications' => $unreadNotifications,
            'isGlobalAdmin' => $isGlobalAdmin,
            'isManager' => $isManager,
            'myOverdueCheckouts' => $myOverdueCheckouts,
            'locationOverdueCheckouts' => $locationOverdueCheckouts,
        ]);
    }
}

