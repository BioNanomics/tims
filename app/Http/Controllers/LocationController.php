<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\User;
use App\Services\RefineryTrustService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class LocationController extends Controller
{
    /**
     * Display a listing of locations.
     * Global admins see all locations, regular users see only their own.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            // Global admins see ALL locations
            $locations = Location::withCount('users')
                ->orderBy('name')
                ->get()
                ->map(fn ($location) => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'description' => $location->description,
                    'role' => $location->getUserRole($user) ?? 'system_admin',
                    'users_count' => $location->users_count,
                    'created_at' => $location->created_at,
                ]);
        } else {
            // Regular users see only their locations. A suspended membership is listed last,
            // as locked: only its name, so the user knows why they can't open it, and no team
            // data (description, role, member count).
            $locations = $user
                ->locations()
                ->withCount('users')
                ->orderBy('name')
                ->get()
                ->map(fn ($location) => $location->pivot->suspended_at !== null
                    ? [
                        'id' => $location->id,
                        'name' => $location->name,
                        'description' => null,
                        'role' => null,
                        'users_count' => null,
                        'created_at' => null,
                        'suspended' => true,
                    ]
                    : [
                        'id' => $location->id,
                        'name' => $location->name,
                        'description' => $location->description,
                        'role' => $location->pivot->role,
                        'users_count' => $location->users_count,
                        'created_at' => $location->created_at,
                        'suspended' => false,
                    ])
                ->sortBy('suspended')
                ->values();
        }

        return Inertia::render('Locations/Index', [
            'userLocations' => $locations,
            'isGlobalAdmin' => $user->isAdmin(),
        ]);
    }

    /**
     * Show the form for creating a new location.
     */
    public function create(): Response
    {
        Gate::authorize('create', Location::class);

        return Inertia::render('Locations/Create');
    }

    /**
     * Store a newly created location.
     */
    public function store(Request $request, RefineryTrustService $refineryTrust): RedirectResponse
    {
        Gate::authorize('create', Location::class);

        // Use validation rules from Location model
        $validated = $request->validate(Location::validationRules());

        $location = Location::create($validated);

        // Make the creator an admin
        $location->addUser($request->user(), 'admin');

        // Every location gets a locked trust relationship with The REFINERY hub.
        $refineryTrust->connect($location, $request->user());

        return redirect()->route('locations.show', $location)
            ->with('success', 'Location created successfully.');
    }

    /**
     * Display the specified location.
     */
    public function show(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        $user = auth()->user();
        $userRole = $location->getUserRole($user);
        $isGlobalAdmin = $user->isAdmin();

        // Check if user can view transaction history (inventory_manager+ role or global admin)
        $canViewTransactionHistory = $isGlobalAdmin || $location->userHasRole($user, 'inventory_manager');

        // Load transaction history only for users with inventory_manager+ role
        $transactionHistory = null;
        if ($canViewTransactionHistory) {
            $transactionHistory = $this->getTransactionHistory($request, $location);
        }

        return Inertia::render('Locations/Show', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
                'description' => $location->description,
                'contact_email' => $location->contact_email,
                'contact_phone' => $location->contact_phone,
                'created_at' => $location->created_at,
            ],
            'contacts' => $location->contacts,
            'userRole' => $userRole ?? ($isGlobalAdmin ? 'system_admin' : null),
            'isGlobalAdmin' => $isGlobalAdmin,
            'can' => [
                'update' => $isGlobalAdmin || Gate::allows('update', $location),
                'delete' => Gate::allows('delete', $location),
                'manageUsers' => $isGlobalAdmin || Gate::allows('manageUsers', $location),
                'manageAccessRequests' => $isGlobalAdmin || Gate::allows('manageAccessRequests', $location),
                'manageInventory' => $isGlobalAdmin || Gate::allows('manageInventory', $location),
                'adjustStock' => $isGlobalAdmin || Gate::allows('adjustStock', $location),
                'manageCategories' => $isGlobalAdmin || Gate::allows('manageCategories', $location),
                'viewTransfers' => $isGlobalAdmin || Gate::allows('viewTransfers', $location),
                'viewTrustRelationships' => $isGlobalAdmin || Gate::allows('viewTrustRelationships', $location),
                'manageStorageLocations' => $isGlobalAdmin || Gate::allows('manageStorageLocations', $location),
                'viewTransactionHistory' => $canViewTransactionHistory,
                'viewShoppingList' => $isGlobalAdmin || Gate::allows('viewShoppingList', $location),
                'viewPurchaseOrders' => $isGlobalAdmin || Gate::allows('viewPurchaseOrders', $location),
                'viewFinances' => $isGlobalAdmin || Gate::allows('viewFinances', $location),
            ],
            'transactionHistory' => $transactionHistory,
            'transactionFilters' => $canViewTransactionHistory ? $request->only(['date_from', 'date_to', 'transaction_type', 'item_search', 'user_id']) : null,
        ]);
    }

    /**
     * Show the form for editing the specified location.
     */
    public function edit(Request $request, Location $location): Response
    {
        Gate::authorize('update', $location);

        return Inertia::render('Locations/Edit', [
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
                'description' => $location->description,
                'contact_email' => $location->contact_email,
                'contact_phone' => $location->contact_phone,
                'require_transfer_approval' => $location->require_transfer_approval,
            ],
            'contacts' => $location->contacts()->orderBy('name')->get()->map(fn ($contact) => [
                'id' => $contact->id,
                'location_id' => $contact->location_id,
                'name' => $contact->name,
                'role' => $contact->role,
                'email' => $contact->email,
                'phone' => $contact->phone,
                'notes' => $contact->notes,
                'display_to_trusted' => $contact->display_to_trusted,
            ]),
            'isGlobalAdmin' => $request->user()->isAdmin(),
        ]);
    }

    /**
     * Update the specified location.
     */
    public function update(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('update', $location);

        // Use validation rules from Location model
        $validated = $request->validate(Location::validationRules());

        $location->update($validated);

        return redirect()->route('locations.show', $location)
            ->with('success', 'Location updated successfully.');
    }

    /**
     * Remove the specified location (soft delete).
     */
    public function destroy(Location $location): RedirectResponse
    {
        Gate::authorize('delete', $location);

        $location->delete();

        return redirect()->route('locations.index')
            ->with('success', 'Location deleted successfully.');
    }

    /**
     * Get transaction history for a location.
     * Aggregates data from item_history and transfers tables.
     */
    private function getTransactionHistory(Request $request, Location $location)
    {
        // Build a union query to combine item history and transfer events
        $itemHistoryQuery = ItemHistory::query()
            ->where('location_id', $location->id)
            ->select([
                'id',
                DB::raw("'item_history' as source_type"),
                'item_id',
                DB::raw('NULL as transfer_id'),
                'event_type as transaction_type',
                'user_id',
                'quantity_change',
                'notes as details',
                'created_at',
            ]);

        // Apply filters to item history
        if ($request->filled('date_from')) {
            $itemHistoryQuery->where('created_at', '>=', $request->input('date_from') . ' 00:00:00');
        }
        if ($request->filled('date_to')) {
            $itemHistoryQuery->where('created_at', '<=', $request->input('date_to') . ' 23:59:59');
        }
        if ($request->filled('transaction_type')) {
            $type = $request->input('transaction_type');
            if ($type === 'stock_adjustments') {
                $itemHistoryQuery->where('event_type', 'stock_adjustment');
            } elseif ($type === 'checkouts') {
                $itemHistoryQuery->whereIn('event_type', ['checkout', 'checkin']);
            }
        }
        if ($request->filled('item_search')) {
            $itemHistoryQuery->whereHas('item', function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->input('item_search') . '%');
            });
        }
        if ($request->filled('user_id')) {
            $itemHistoryQuery->where('user_id', $request->input('user_id'));
        }

        // Build transfer query - get transfers involving this location
        $transferQuery = Transfer::query()
            ->where(function ($q) use ($location) {
                $q->where('source_location_id', $location->id)
                  ->orWhere('destination_location_id', $location->id);
            })
            ->whereHas('transferItems') // Only transfers with items
            ->select([
                'id',
                DB::raw("'transfer' as source_type"),
                DB::raw('NULL as item_id'),
                'id as transfer_id',
                DB::raw("CASE
                    WHEN source_location_id = {$location->id} THEN 'transfer_out'
                    ELSE 'transfer_in'
                END as transaction_type"),
                'requested_by_user_id as user_id',
                DB::raw('NULL as quantity_change'),
                'notes as details',
                'created_at',
            ]);

        // Apply filters to transfers
        if ($request->filled('date_from')) {
            $transferQuery->where('created_at', '>=', $request->input('date_from') . ' 00:00:00');
        }
        if ($request->filled('date_to')) {
            $transferQuery->where('created_at', '<=', $request->input('date_to') . ' 23:59:59');
        }
        if ($request->filled('transaction_type')) {
            $type = $request->input('transaction_type');
            if ($type === 'transfers') {
                // Keep all transfers
            } else {
                // Exclude transfers if filtering for other types
                $transferQuery->whereRaw('1 = 0');
            }
        }
        if ($request->filled('user_id')) {
            $transferQuery->where('requested_by_user_id', $request->input('user_id'));
        }

        // Combine queries using union
        $combinedQuery = $itemHistoryQuery->union($transferQuery);

        // Wrap in a subquery to enable ordering and pagination
        $transactions = DB::table(DB::raw("({$combinedQuery->toSql()}) as transactions"))
            ->mergeBindings($combinedQuery->getQuery())
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        // Load related data for each transaction
        $transactions->getCollection()->transform(function ($transaction) {
            if ($transaction->source_type === 'item_history') {
                $history = ItemHistory::with(['item:id,name', 'user:id,name'])
                    ->find($transaction->id);
                if ($history) {
                    $transaction->item = $history->item;
                    $transaction->user = $history->user;
                }
            } elseif ($transaction->source_type === 'transfer') {
                $transfer = Transfer::with([
                    'transferItems.sourceItem:id,name,deleted_at',
                    'transferItems.destinationItem:id,name',
                    'requestedBy:id,name',
                    'sourceLocation:id,name',
                    'destinationLocation:id,name',
                ])
                ->find($transaction->transfer_id);
                if ($transfer) {
                    $transaction->transfer = $transfer;
                    $transaction->user = $transfer->requestedBy;
                    // For transfers, we'll show the first item or a summary
                    $transaction->item = $transfer->transferItems->first()?->sourceItem;
                }
            }
            return $transaction;
        });

        return $transactions;
    }
}
