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
                ->get()
                ->map(function ($location) use ($user) {
                    $location->pivot = (object) ['role' => $location->getUserRole($user) ?? 'system_admin'];
                    return $location;
                });
        } else {
            $locations = $user->locations()
                ->withCount('items')
                ->withPivot('role')
                ->get();
        }

        $locationIds = $locations->pluck('id');

        // Get item IDs for user's locations
        $itemIds = Item::whereIn('location_id', $locationIds)->pluck('id');

        // Quick stats
        $stats = [
            'total_locations' => $locations->count(),
            'total_items' => Item::whereIn('location_id', $locationIds)->count(),
            'low_stock_items' => Item::whereIn('location_id', $locationIds)
                ->whereColumn('quantity_on_hand', '<=', 'restock_threshold')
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
                    'source_location' => $transfer->sourceLocation?->name ?? 'Awaiting pairing',
                    'destination_location' => $transfer->destinationLocation?->name ?? 'Awaiting pairing',
                    'requested_by' => $transfer->requestedBy->name,
                    'created_at' => $transfer->created_at,
                    'type' => $transfer->transfer_type,
                ];
            });

        // Low stock items
        $lowStockItems = Item::with('location')
            ->whereIn('location_id', $locationIds)
            ->whereColumn('quantity_on_hand', '<=', 'restock_threshold')
            ->orderBy('quantity_on_hand')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'reorder_point' => $item->restock_threshold,
                'location_id' => $item->location_id,
                'location_name' => $item->location->name,
            ]);

        // Unread notifications count
        $unreadNotifications = $user->unreadNotifications()->count();

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'locations' => $locations,
            'recentCheckouts' => $recentCheckouts,
            'pendingTransfers' => $pendingTransfers,
            'lowStockItems' => $lowStockItems,
            'unreadNotifications' => $unreadNotifications,
            'isGlobalAdmin' => $isGlobalAdmin,
        ]);
    }
}

