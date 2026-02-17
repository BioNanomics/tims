<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use App\Notifications\TransferRequestNotification;
use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TransferController extends Controller
{
    /**
     * Get destination items with vendor item numbers and SKUs for searchable dropdown.
     * Returns items with id, name, sku, quantity_on_hand, price, and vendor_item_numbers (includes both item_number and vendor_sku).
     *
     * @param  int  $locationId
     * @return array<int, array{id: int, name: string, sku: string|null, quantity_on_hand: int, price: string|null, vendor_item_numbers: array<string>}>
     */
    protected function getDestinationItemsWithVendors(int $locationId): array
    {
        return Item::where('location_id', $locationId)
            ->with(['vendors' => function ($query) {
                $query->select('vendors.id', 'vendors.name')
                      ->withPivot('item_number', 'vendor_sku');
            }])
            ->select(['id', 'name', 'sku', 'quantity_on_hand', 'price'])
            ->orderBy('name')
            ->get()
            ->map(function ($item) {
                // Collect both item_number and vendor_sku from pivot
                $vendorNumbers = [];
                foreach ($item->vendors as $vendor) {
                    if ($vendor->pivot->item_number) {
                        $vendorNumbers[] = $vendor->pivot->item_number;
                    }
                    if ($vendor->pivot->vendor_sku) {
                        $vendorNumbers[] = $vendor->pivot->vendor_sku;
                    }
                }

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'quantity_on_hand' => $item->quantity_on_hand,
                    'price' => $item->price,
                    'vendor_item_numbers' => $vendorNumbers,
                ];
            })
            ->toArray();
    }

    /**
     * Display a listing of transfers for a location.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('viewTransfers', $location);

        $query = Transfer::query()
            ->where(function ($q) use ($location) {
                $q->where('source_location_id', $location->id)
                  ->orWhere('destination_location_id', $location->id);
            })
            ->with([
                'sourceLocation',
                'destinationLocation',
                'requestedBy',
                'approvedBy',
                'transferItems.sourceItem',
                'transferItems.destinationItem',
            ]);

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by type (check transfer items)
        if ($request->filled('type')) {
            $query->whereHas('transferItems', function ($q) use ($request) {
                $q->where('transfer_type', $request->input('type'));
            });
        }

        // Filter by direction
        if ($request->filled('direction')) {
            if ($request->input('direction') === 'outgoing') {
                $query->where('source_location_id', $location->id);
            } elseif ($request->input('direction') === 'incoming') {
                $query->where('destination_location_id', $location->id);
            }
        }

        // Filter by partner location
        if ($request->filled('partner_location')) {
            $partnerLocationId = $request->input('partner_location');
            $query->where(function ($q) use ($location, $partnerLocationId) {
                $q->where(function ($subQ) use ($location, $partnerLocationId) {
                    // Outgoing: partner is destination
                    $subQ->where('source_location_id', $location->id)
                         ->where('destination_location_id', $partnerLocationId);
                })->orWhere(function ($subQ) use ($location, $partnerLocationId) {
                    // Incoming: partner is source
                    $subQ->where('destination_location_id', $location->id)
                         ->where('source_location_id', $partnerLocationId);
                });
            });
        }

        $transfers = $query->orderBy('created_at', 'desc')->paginate(20);

        // Get all unique partner locations for filter dropdown
        $partnerLocations = Location::query()
            ->whereIn('id', function ($query) use ($location) {
                $query->select('source_location_id')
                    ->from('transfers')
                    ->where('destination_location_id', $location->id)
                    ->union(
                        \DB::table('transfers')
                            ->select('destination_location_id')
                            ->where('source_location_id', $location->id)
                    );
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        // Get available filter options (only show options that have data)
        $baseQuery = Transfer::query()
            ->where(function ($q) use ($location) {
                $q->where('source_location_id', $location->id)
                  ->orWhere('destination_location_id', $location->id);
            });

        // Available statuses
        $availableStatuses = (clone $baseQuery)
            ->select('status')
            ->distinct()
            ->pluck('status')
            ->toArray();

        // Available directions
        $hasIncoming = (clone $baseQuery)
            ->where('destination_location_id', $location->id)
            ->exists();
        $hasOutgoing = (clone $baseQuery)
            ->where('source_location_id', $location->id)
            ->exists();

        $availableDirections = [];
        if ($hasIncoming) {
            $availableDirections[] = 'incoming';
        }
        if ($hasOutgoing) {
            $availableDirections[] = 'outgoing';
        }

        return Inertia::render('Locations/Transfers/Index', [
            'location' => $location,
            'transfers' => $transfers,
            'filters' => $request->only(['status', 'type', 'direction', 'partner_location']),
            'partnerLocations' => $partnerLocations,
            'availableStatuses' => $availableStatuses,
            'availableDirections' => $availableDirections,
        ]);
    }

    /**
     * Get location-specific data for transfer creation (items and trusted locations).
     * Used when switching locations in the transfer creation form.
     */
    public function getLocationData(Request $request, Location $location): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for outgoing transfers) with vendor relationships
        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries
        $items = $location->items()
            ->with([
                'vendors',
                'activeCheckouts',
                'outgoingTransferItems' => function ($query) {
                    $query->whereHas('transfer', function ($q) {
                        $q->where('status', 'pending');
                    })
                    ->where(function ($q) {
                        $q->where('transfer_type', 'permanent')
                          ->orWhere(function ($subQ) {
                              $subQ->where('transfer_type', 'loan')
                                   ->whereNull('actual_return_at');
                          });
                    })
                    ->with('transfer:id,status');
                }
            ])
            ->orderBy('name')
            ->get();

        // Get trusted locations (where we can send/request transfers with auto-approval)
        // Include charge settings for each relationship
        $outgoingTrustRelationships = $location->outgoingTrustRequests()
            ->where('status', 'approved')
            ->with('requestedLocation')
            ->get();

        $incomingTrustRelationships = $location->incomingTrustRequests()
            ->where('status', 'approved')
            ->with('requesterLocation')
            ->get();

        // Build trusted locations array with their charge settings
        $trustedLocationsData = [];

        foreach ($outgoingTrustRelationships as $rel) {
            // Skip if the related location has been deleted
            if (!$rel->requestedLocation) {
                continue;
            }

            $otherLocationId = $rel->requested_location_id;
            $trustedLocationsData[$otherLocationId] = [
                'id' => $rel->requestedLocation->id,
                'name' => $rel->requestedLocation->name,
                'charge_setting' => $rel->getChargeSettingForSender($otherLocationId),
                'current_location_charge_setting' => $rel->getChargeSettingForSender($location->id),
            ];
        }

        foreach ($incomingTrustRelationships as $rel) {
            // Skip if the related location has been deleted
            if (!$rel->requesterLocation) {
                continue;
            }

            $otherLocationId = $rel->requester_location_id;
            if (!isset($trustedLocationsData[$otherLocationId])) {
                $trustedLocationsData[$otherLocationId] = [
                    'id' => $rel->requesterLocation->id,
                    'name' => $rel->requesterLocation->name,
                    'charge_setting' => $rel->getChargeSettingForSender($otherLocationId),
                    'current_location_charge_setting' => $rel->getChargeSettingForSender($location->id),
                ];
            }
        }

        $trustedLocations = array_values($trustedLocationsData);

        return response()->json([
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
            'items' => $items,
            // Use distinct key name to match the Inertia prop naming convention
            // This avoids confusion with the navigation's trustedLocations (browsing permissions)
            'trustedPartnersForTransfer' => $trustedLocations,
        ]);
    }

    /**
     * Store cart data in session and redirect to transfer create page.
     * This avoids 414 Request-URI Too Large errors when cart data is too large for URL query params.
     */
    public function prepareCartTransfer(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'cart_items' => 'required|array',
            'cart_items.*.item_id' => 'required|integer',
            'cart_items.*.quantity' => 'required|integer|min:1',
            'direction' => 'required|string|in:incoming,outgoing',
            'other_location_id' => 'required|integer',
        ]);

        // Store cart data in session using flash (will be retrieved by create() method)
        // Flash data is specifically designed for redirect scenarios
        $request->session()->flash('transfer_cart_data', [
            'cart_items' => $validated['cart_items'],
            'direction' => $validated['direction'],
            'other_location_id' => $validated['other_location_id'],
        ]);

        // Redirect to create page
        return redirect()->route('locations.transfers.create', $location->id);
    }

    /**
     * Show the form for creating a new transfer.
     */
    public function create(Request $request, Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get all locations where the user has inventory_manager or admin role
        // This allows users to select which location should initiate the transfer
        $eligibleLocations = $request->user()->locations()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->wherePivotNull('suspended_at')
            ->select(['locations.id', 'locations.name'])
            ->orderBy('name')
            ->get()
            ->map(fn($loc) => [
                'id' => $loc->id,
                'name' => $loc->name,
            ])
            ->values()
            ->toArray();

        // Get items from this location (for outgoing transfers) with vendor relationships
        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries
        $items = $location->items()
            ->with([
                'vendors',
                'activeCheckouts',
                'outgoingTransferItems' => function ($query) {
                    $query->whereHas('transfer', function ($q) {
                        $q->where('status', 'pending');
                    })
                    ->where(function ($q) {
                        $q->where('transfer_type', 'permanent')
                          ->orWhere(function ($subQ) {
                              $subQ->where('transfer_type', 'loan')
                                   ->whereNull('actual_return_at');
                          });
                    })
                    ->with('transfer:id,status');
                }
            ])
            ->orderBy('name')
            ->get();

        // Get trusted locations (where we can send/request transfers with auto-approval)
        // Include charge settings for each relationship
        $outgoingTrustRelationships = $location->outgoingTrustRequests()
            ->where('status', 'approved')
            ->with('requestedLocation')
            ->get();

        $incomingTrustRelationships = $location->incomingTrustRequests()
            ->where('status', 'approved')
            ->with('requesterLocation')
            ->get();

        // Build trusted locations array with their charge settings
        // Each location needs TWO charge settings:
        // 1. How THEY charge when THEY send items (used for incoming requests)
        // 2. How the CURRENT location charges when sending TO them (used for outgoing transfers)
        $trustedLocationsData = [];

        foreach ($outgoingTrustRelationships as $rel) {
            // Skip if the related location has been deleted
            if (!$rel->requestedLocation) {
                continue;
            }

            $otherLocationId = $rel->requested_location_id;
            $trustedLocationsData[$otherLocationId] = [
                'id' => $rel->requestedLocation->id,
                'name' => $rel->requestedLocation->name,
                // How the other location charges when they send (used for incoming requests)
                'charge_setting' => $rel->getChargeSettingForSender($otherLocationId),
                // How the current location charges when sending to them (used for outgoing transfers)
                'current_location_charge_setting' => $rel->getChargeSettingForSender($location->id),
            ];
        }

        foreach ($incomingTrustRelationships as $rel) {
            // Skip if the related location has been deleted
            if (!$rel->requesterLocation) {
                continue;
            }

            $otherLocationId = $rel->requester_location_id;
            if (!isset($trustedLocationsData[$otherLocationId])) {
                $trustedLocationsData[$otherLocationId] = [
                    'id' => $rel->requesterLocation->id,
                    'name' => $rel->requesterLocation->name,
                    // How the other location charges when they send (used for incoming requests)
                    'charge_setting' => $rel->getChargeSettingForSender($otherLocationId),
                    // How the current location charges when sending to them (used for outgoing transfers)
                    'current_location_charge_setting' => $rel->getChargeSettingForSender($location->id),
                ];
            }
        }

        $trustedLocations = array_values($trustedLocationsData);

        // Note: We no longer pass a single currentLocationChargeSetting
        // Instead, each trusted location has its own current_location_charge_setting
        // This allows different charge settings for different destination locations

        // Check for pre-selected item (when coming from item show page - outgoing transfer)
        $preselectedItemId = null;
        if ($request->has('item_id') && !$request->has('direction')) {
            $itemId = (int) $request->query('item_id');
            // Verify the item belongs to this location
            if ($items->contains('id', $itemId)) {
                $preselectedItemId = $itemId;
            }
        }

        // Check for incoming transfer pre-selection (from trusted inventory browsing)
        $preselectedDirection = null;
        $preselectedOtherLocationId = null;
        $preselectedSourceItemId = null;
        $preselectedSourceLocation = null;
        $filteredEligibleLocations = $eligibleLocations;

        if ($request->query('direction') === 'incoming' && $request->has('other_location_id')) {
            $otherLocationId = (int) $request->query('other_location_id');

            // Find the source location
            $sourceLocation = Location::find($otherLocationId);

            if ($sourceLocation) {
                // Find which of the user's eligible locations have a trust relationship with the source location
                $eligibleLocationIds = collect($eligibleLocations)->pluck('id')->toArray();

                // Query for trust relationships between source location and eligible locations
                $trustRelationships = \App\Models\TrustRelationship::where('status', 'approved')
                    ->where(function ($query) use ($otherLocationId, $eligibleLocationIds) {
                        $query->where(function ($q) use ($otherLocationId, $eligibleLocationIds) {
                            // Source is requester, eligible location is requested
                            $q->where('requester_location_id', $otherLocationId)
                              ->whereIn('requested_location_id', $eligibleLocationIds);
                        })->orWhere(function ($q) use ($otherLocationId, $eligibleLocationIds) {
                            // Source is requested, eligible location is requester
                            $q->where('requested_location_id', $otherLocationId)
                              ->whereIn('requester_location_id', $eligibleLocationIds);
                        });
                    })
                    ->get();

                // Build a set of eligible location IDs that have trust with source
                $trustedEligibleLocationIds = [];
                foreach ($trustRelationships as $rel) {
                    if ($rel->requester_location_id == $otherLocationId) {
                        $trustedEligibleLocationIds[] = $rel->requested_location_id;
                    } else {
                        $trustedEligibleLocationIds[] = $rel->requester_location_id;
                    }
                }

                // If there are eligible locations with trust relationship
                if (!empty($trustedEligibleLocationIds)) {
                    $preselectedDirection = 'incoming';
                    $preselectedOtherLocationId = $otherLocationId;

                    // Get the charge setting for the source location
                    // Find a trust relationship to get the charge setting
                    $sampleTrustRel = $trustRelationships->first();
                    $sourceChargesSetting = $sampleTrustRel->getChargeSettingForSender($otherLocationId);

                    $preselectedSourceLocation = [
                        'id' => $sourceLocation->id,
                        'name' => $sourceLocation->name,
                        'charge_setting' => $sourceChargesSetting,
                    ];

                    // Filter eligible locations to only those with trust relationship
                    $filteredEligibleLocations = array_filter($eligibleLocations, function ($loc) use ($trustedEligibleLocationIds) {
                        return in_array($loc['id'], $trustedEligibleLocationIds);
                    });
                    $filteredEligibleLocations = array_values($filteredEligibleLocations);

                    // Pre-select the source item if provided
                    if ($request->has('item_id')) {
                        $preselectedSourceItemId = (int) $request->query('item_id');
                    }
                }
            }
        }

        // Check for cart data in session flash (takes precedence over query params to avoid 414 errors)
        // Flash data is automatically cleared after being retrieved
        $cartData = $request->session()->get('transfer_cart_data');
        $cartItemsJson = null;

        if ($cartData) {
            // Convert cart data to JSON string for frontend
            $cartItemsJson = json_encode($cartData['cart_items']);

            // Override query params with session data if present
            if (!$preselectedDirection && isset($cartData['direction'])) {
                $preselectedDirection = $cartData['direction'];
            }
            if (!$preselectedOtherLocationId && isset($cartData['other_location_id'])) {
                $preselectedOtherLocationId = $cartData['other_location_id'];
            }

            // Note: Flash data is automatically cleared after this request
        } else {
            // Fall back to query parameter for backward compatibility
            $cartItemsJson = $request->query('cart_items');
        }

        return Inertia::render('Locations/Transfers/Create', [
            'location' => $location,
            'items' => $items,
            // Use distinct prop name to avoid overwriting the shared 'trustedLocations' prop
            // from HandleInertiaRequests middleware (which is for navigation browsing permissions)
            'trustedPartnersForTransfer' => $trustedLocations,
            'eligibleLocations' => $filteredEligibleLocations,
            'preselectedItemId' => $preselectedItemId,
            // For incoming transfer pre-selection
            'preselectedDirection' => $preselectedDirection,
            'preselectedOtherLocationId' => $preselectedOtherLocationId,
            'preselectedSourceItemId' => $preselectedSourceItemId,
            'preselectedSourceLocation' => $preselectedSourceLocation,
            // For shopping cart pre-selection (from session or query param)
            'preselectedCartItems' => $cartItemsJson,
        ]);
    }

    /**
     * Get items from a trusted location (for incoming transfer requests).
     */
    public function getItemsFromLocation(Location $location, Location $sourceLocation): \Illuminate\Http\JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify trust relationship exists between these locations
        $hasTrust = \App\Models\TrustRelationship::where(function ($q) use ($location, $sourceLocation) {
            $q->where('requester_location_id', $location->id)
              ->where('requested_location_id', $sourceLocation->id);
        })->orWhere(function ($q) use ($location, $sourceLocation) {
            $q->where('requester_location_id', $sourceLocation->id)
              ->where('requested_location_id', $location->id);
        })->where('status', 'approved')->whereNull('revoked_at')->exists();

        if (!$hasTrust) {
            return response()->json(['error' => 'No trust relationship with this location.'], 403);
        }

        // Get all items with appended attributes (available_quantity, checked_out_quantity) and vendor relationships
        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries
        $items = $sourceLocation->items()
            ->with([
                'vendors',
                'activeCheckouts',
                'outgoingTransferItems' => function ($query) {
                    $query->whereHas('transfer', function ($q) {
                        $q->where('status', 'pending');
                    })
                    ->where(function ($q) {
                        $q->where('transfer_type', 'permanent')
                          ->orWhere(function ($subQ) {
                              $subQ->where('transfer_type', 'loan')
                                   ->whereNull('actual_return_at');
                          });
                    })
                    ->with('transfer:id,status');
                }
            ])
            ->orderBy('name')
            ->get()
            ->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'available_quantity' => $item->available_quantity,
                'checked_out_quantity' => $item->checked_out_quantity,
                'price' => $item->price,
                'vendors' => $item->vendors->map(fn ($vendor) => [
                    'id' => $vendor->id,
                    'name' => $vendor->name,
                    'item_number' => $vendor->pivot->item_number,
                ]),
            ]);

        return response()->json($items);
    }

    /**
     * Store a newly created transfer.
     *
     * Supports both single-item (legacy) and multi-item formats:
     * - Legacy: item_id + quantity (single item)
     * - Multi-item: items[] array with each item having item_id, quantity, and optional receipt config
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        // Validate and use selected_location_id if provided (for multi-location users)
        $selectedLocationId = $request->input('selected_location_id', $location->id);

        // Verify the user has permission to create transfers from the selected location
        if ($selectedLocationId != $location->id) {
            $selectedLocation = Location::findOrFail($selectedLocationId);
            Gate::authorize('manageInventory', $selectedLocation);
            // Use the selected location for the transfer
            $location = $selectedLocation;
        }

        $isAdHoc = $request->boolean('use_pairing_code');
        $isMultiItem = $request->has('items') && is_array($request->input('items'));
        $usedLegacyFormat = !$isMultiItem && ($request->has('item_id') || $request->has('quantity'));

        // Different validation rules for trusted vs ad-hoc transfers
        if ($isAdHoc) {
            // Ad-hoc transfer - no destination/source location required
            if ($isMultiItem) {
                $rules = [
                    'selected_location_id' => 'nullable|exists:locations,id',
                    'direction' => 'required|in:outgoing,incoming',
                    'use_pairing_code' => 'required|boolean',
                    'items' => [
                        'required_if:direction,outgoing',
                        'nullable',
                        'array',
                        function ($attribute, $value, $fail) use ($request) {
                            // Only require min:1 for outgoing transfers
                            if ($request->input('direction') === 'outgoing' && (!is_array($value) || count($value) < 1)) {
                                $fail('The items field must have at least 1 items.');
                            }
                        },
                    ],
                    'items.*.item_id' => 'required|exists:items,id',
                    'items.*.quantity' => 'required|integer|min:1',
                    // Per-item transfer type
                    'items.*.transfer_type' => 'required|in:permanent,loan',
                    'items.*.expected_return_at' => 'nullable|date|after:now',
                    'notes' => 'nullable|string',
                ];
                $validated = $request->validate($rules);
            } else {
                $validated = $request->validate([
                    'selected_location_id' => 'nullable|exists:locations,id',
                    'direction' => 'required|in:outgoing,incoming',
                    'use_pairing_code' => 'required|boolean',
                    'item_id' => 'required_if:direction,outgoing|nullable|exists:items,id',
                    'quantity' => 'required_if:direction,outgoing|nullable|integer|min:1',
                    'transfer_type' => 'required|in:permanent,loan',
                    'expected_return_at' => 'nullable|date|after:now',
                    'notes' => 'nullable|string',
                ]);
                // Convert legacy format to items array
                if (isset($validated['item_id']) && isset($validated['quantity'])) {
                    $validated['items'] = [[
                        'item_id' => $validated['item_id'],
                        'quantity' => $validated['quantity'],
                        'transfer_type' => $validated['transfer_type'] ?? 'permanent',
                        'expected_return_at' => $validated['expected_return_at'] ?? null,
                    ]];
                }
            }
        } else {
            // Trusted transfer - destination/source required
            if ($isMultiItem) {
                $rules = [
                    'selected_location_id' => 'nullable|exists:locations,id',
                    'direction' => 'required|in:outgoing,incoming',
                    'other_location_id' => 'required|exists:locations,id|different:' . $location->id,
                    'items' => 'required|array|min:1',
                    'items.*.item_id' => 'required|exists:items,id',
                    'items.*.quantity' => 'required|integer|min:1',
                    // Per-item transfer type
                    'items.*.transfer_type' => 'required|in:permanent,loan',
                    'items.*.expected_return_at' => 'nullable|date|after:now',
                    // Per-item receipt configuration
                    'items.*.completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
                    'items.*.merge_with_item_id' => 'nullable|exists:items,id',
                    'items.*.new_item_name' => 'nullable|string|max:255',
                    'items.*.new_item_sku' => 'nullable|string|max:255',
                    'items.*.new_item_price' => 'nullable|numeric|min:0',
                    'items.*.new_item_notes' => 'nullable|string',
                    'notes' => 'nullable|string',
                    // Charge preference (for trusted transfers)
                    'charge_applied' => 'nullable|boolean',
                    // Price confirmation fields (for sender-initiated transfers with pricing)
                    'calculated_charge_amount' => 'nullable|numeric|min:0',
                    'override_charge_amount' => 'nullable|numeric|min:0',
                    'price_confirmed' => 'nullable|boolean',
                ];
            } else {
                $rules = [
                    'selected_location_id' => 'nullable|exists:locations,id',
                    'direction' => 'required|in:outgoing,incoming',
                    'other_location_id' => 'required|exists:locations,id|different:' . $location->id,
                    'item_id' => 'required|exists:items,id',
                    'quantity' => 'required|integer|min:1',
                    // Transfer type (legacy single-item or fallback)
                    'transfer_type' => 'required|in:permanent,loan',
                    'expected_return_at' => 'nullable|date|after:now',
                    'notes' => 'nullable|string',
                    // Receipt configuration (for incoming transfers only) - legacy single item
                    'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
                    'merge_with_item_id' => 'nullable|exists:items,id',
                    'new_item_name' => 'nullable|string|max:255',
                    'new_item_sku' => 'nullable|string|max:255',
                    'new_item_price' => 'nullable|numeric|min:0',
                    'new_item_notes' => 'nullable|string',
                    // Charge preference (for trusted transfers)
                    'charge_applied' => 'nullable|boolean',
                    // Price confirmation fields (for sender-initiated transfers with pricing)
                    'calculated_charge_amount' => 'nullable|numeric|min:0',
                    'override_charge_amount' => 'nullable|numeric|min:0',
                    'price_confirmed' => 'nullable|boolean',
                ];
            }

            $validated = $request->validate($rules, [
                'other_location_id.different' => 'Cannot transfer items to the same location. Please select a different destination.',
            ]);

            // Convert legacy format to items array
            if (!$isMultiItem && isset($validated['item_id']) && isset($validated['quantity'])) {
                $validated['items'] = [[
                    'item_id' => $validated['item_id'],
                    'quantity' => $validated['quantity'],
                    // Per-item transfer type (use transfer-level for legacy format)
                    'transfer_type' => $validated['transfer_type'] ?? 'permanent',
                    'expected_return_at' => $validated['expected_return_at'] ?? null,
                    'completion_option' => $validated['completion_option'] ?? null,
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'new_item_name' => $validated['new_item_name'] ?? null,
                    'new_item_sku' => $validated['new_item_sku'] ?? null,
                    'new_item_price' => $validated['new_item_price'] ?? null,
                    'new_item_notes' => $validated['new_item_notes'] ?? null,
                ]];
            }
        }

        DB::beginTransaction();
        try {
            if ($isAdHoc) {
                // Ad-hoc transfer with pairing code
                $pairingCode = Transfer::generatePairingCode();

                // Use selected_location_id if provided (for multi-location users), otherwise use route location
                $initiatingLocationId = $validated['selected_location_id'] ?? $location->id;
                $initiatingLocation = $initiatingLocationId === $location->id ? $location : Location::findOrFail($initiatingLocationId);

                // Verify user has permission to manage inventory at the initiating location
                Gate::authorize('manageInventory', $initiatingLocation);

                if ($validated['direction'] === 'outgoing') {
                    // Sender-initiated: we are source, destination unknown
                    // Validate all items first
                    $items = $validated['items'] ?? [];
                    $totalQuantity = 0;
                    $validatedItems = [];

                    foreach ($items as $index => $itemData) {
                        $item = Item::findOrFail($itemData['item_id']);

                        // Use legacy error keys if legacy format was used
                        $itemIdKey = $usedLegacyFormat ? 'item_id' : "items.{$index}.item_id";
                        $quantityKey = $usedLegacyFormat ? 'quantity' : "items.{$index}.quantity";

                        if ($item->location_id !== $initiatingLocationId) {
                            DB::rollBack();
                            return back()->withErrors([$itemIdKey => "Item '{$item->name}' does not belong to this location."]);
                        }
                        if ($item->available_quantity < $itemData['quantity']) {
                            DB::rollBack();
                            return back()->withErrors([$quantityKey => "Cannot transfer {$itemData['quantity']} units of '{$item->name}'. Only {$item->available_quantity} units available."]);
                        }

                        // Get per-item transfer type (required for each item)
                        $itemTransferType = $itemData['transfer_type'] ?? 'permanent';
                        $itemExpectedReturn = $itemData['expected_return_at'] ?? null;

                        $validatedItems[] = [
                            'item' => $item,
                            'quantity' => $itemData['quantity'],
                            'transfer_type' => $itemTransferType,
                            'expected_return_at' => $itemExpectedReturn,
                        ];
                        $totalQuantity += $itemData['quantity'];
                    }

                    $transfer = Transfer::create([
                        'source_location_id' => $initiatingLocationId,
                        'destination_location_id' => null, // Will be set when receiver joins
                        'status' => 'pending',
                        'quantity_requested' => $totalQuantity, // Total across all items (for backward compat)
                        'requested_by_user_id' => $request->user()->id,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => false,
                        'join_token' => $pairingCode,
                        'join_token_expires_at' => now()->addDays(7), // 7 days expiration
                        // Sender approval is pending - they must approve after receiver joins
                        'sender_approved_at' => null,
                        'sender_approved_by_user_id' => null,
                    ]);

                    // Create transfer items for each item
                    foreach ($validatedItems as $validatedItem) {
                        TransferItem::create([
                            'transfer_id' => $transfer->id,
                            'source_item_id' => $validatedItem['item']->id,
                            'quantity' => $validatedItem['quantity'],
                            'transfer_type' => $validatedItem['transfer_type'],
                            'expected_return_at' => $validatedItem['expected_return_at'],
                        ]);

                        // Log history for each item
                        ItemHistory::log(
                            $validatedItem['item'],
                            'transfer_requested',
                            $request->user(),
                            null,
                            "Ad-hoc transfer initiated (Transfer #{$transfer->id})",
                            ['transfer_id' => $transfer->id]
                        );
                    }

                    $itemCount = count($validatedItems);
                    $successMessage = $itemCount > 1
                        ? "Transfer created with {$itemCount} items! Share the link with the recipient to complete the transfer."
                        : "Transfer created! Share the link with the recipient to complete the transfer.";
                } else {
                    // Receiver-initiated: we are destination, source unknown
                    // Can't select items since source is unknown
                    $transfer = Transfer::create([
                        'source_location_id' => null, // Will be set when sender joins
                        'destination_location_id' => $initiatingLocationId,
                        'status' => 'pending',
                        'quantity_requested' => 0, // Will be set when sender joins with items
                        'requested_by_user_id' => $request->user()->id,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => false,
                        'join_token' => $pairingCode,
                        'join_token_expires_at' => now()->addDays(7), // 7 days expiration
                        // Receiver approval is pending - they must approve after sender joins
                        'receiver_approved_at' => null,
                        'receiver_approved_by_user_id' => null,
                    ]);

                    $successMessage = "Transfer request created! Share the link with the sender to complete the transfer.";
                }
            } else {
                // Trusted transfer with known location
                // Use selected_location_id if provided (for multi-location users), otherwise use route location
                $initiatingLocationId = (int) ($validated['selected_location_id'] ?? $location->id);
                $initiatingLocation = $initiatingLocationId === $location->id ? $location : Location::findOrFail($initiatingLocationId);

                // Verify user has permission to manage inventory at the initiating location
                Gate::authorize('manageInventory', $initiatingLocation);

                if ($validated['direction'] === 'outgoing') {
                    $sourceLocationId = $initiatingLocationId;
                    $destinationLocationId = (int) $validated['other_location_id'];
                    $sourceLocation = $initiatingLocation;
                    $destinationLocation = Location::findOrFail($destinationLocationId);
                } else {
                    $sourceLocationId = (int) $validated['other_location_id'];
                    $destinationLocationId = $initiatingLocationId;
                    $sourceLocation = Location::findOrFail($sourceLocationId);
                    $destinationLocation = $initiatingLocation;
                }

                // Validate all items first
                $items = $validated['items'] ?? [];
                $totalQuantity = 0;
                $validatedItems = [];

                foreach ($items as $index => $itemData) {
                    $item = Item::findOrFail($itemData['item_id']);

                    // Use legacy error keys if legacy format was used
                    $itemIdKey = $usedLegacyFormat ? 'item_id' : "items.{$index}.item_id";
                    $quantityKey = $usedLegacyFormat ? 'quantity' : "items.{$index}.quantity";

                    if ($item->location_id !== $sourceLocationId) {
                        DB::rollBack();
                        return back()->withErrors([$itemIdKey => "Item '{$item->name}' does not belong to the source location."]);
                    }
                    if ($item->available_quantity < $itemData['quantity']) {
                        DB::rollBack();
                        return back()->withErrors([$quantityKey => "Cannot transfer {$itemData['quantity']} units of '{$item->name}'. Only {$item->available_quantity} units available."]);
                    }

                    // Get per-item transfer type (required for each item)
                    $itemTransferType = $itemData['transfer_type'] ?? 'permanent';
                    $itemExpectedReturn = $itemData['expected_return_at'] ?? null;

                    $validatedItems[] = [
                        'item' => $item,
                        'quantity' => $itemData['quantity'],
                        'transfer_type' => $itemTransferType,
                        'expected_return_at' => $itemExpectedReturn,
                        'completion_option' => $itemData['completion_option'] ?? null,
                        'merge_with_item_id' => $itemData['merge_with_item_id'] ?? null,
                        'new_item_name' => $itemData['new_item_name'] ?? null,
                        'new_item_sku' => $itemData['new_item_sku'] ?? null,
                        'new_item_price' => $itemData['new_item_price'] ?? null,
                        'new_item_notes' => $itemData['new_item_notes'] ?? null,
                    ];
                    $totalQuantity += $itemData['quantity'];
                }

                // Verify trust relationship exists
                $hasTrust = \App\Models\TrustRelationship::where(function ($q) use ($sourceLocationId, $destinationLocationId) {
                    $q->where('requester_location_id', $sourceLocationId)
                      ->where('requested_location_id', $destinationLocationId);
                })->orWhere(function ($q) use ($sourceLocationId, $destinationLocationId) {
                    $q->where('requester_location_id', $destinationLocationId)
                      ->where('requested_location_id', $sourceLocationId);
                })->where('status', 'approved')->whereNull('revoked_at')->exists();

                if (!$hasTrust) {
                    DB::rollBack();
                    return back()->withErrors(['other_location_id' => 'No trust relationship with this location. Use pairing code for ad-hoc transfers.']);
                }

                // Determine if approval is required from the other party
                $requireApproval = $sourceLocation->require_transfer_approval || $destinationLocation->require_transfer_approval;

                // Initiator is always considered approved (implicit approval by creation)
                $isOutgoing = $validated['direction'] === 'outgoing';
                $initiatorIsSender = $isOutgoing;
                $initiatorIsReceiver = !$isOutgoing;

                // Check if any items have receipt configuration (for incoming transfers)
                $hasReceiptConfig = $initiatorIsReceiver && collect($validatedItems)->contains(fn ($i) => $i['completion_option'] !== null);

                // Prepare transfer-level receipt config for backward compatibility
                $receiptConfig = [];
                if ($hasReceiptConfig) {
                    $receiptConfig = [
                        'receipt_configured_at' => now(),
                        'receipt_configured_by_user_id' => $request->user()->id,
                    ];
                }

                // Prepare pricing data for trusted transfers with pricing enabled
                // Calculate charge amount for BOTH sender-initiated and receiver-initiated transfers
                // This ensures getEffectiveChargeAmount() returns the correct value
                $pricingConfig = [];

                // Calculate total from items (only permanent transfers, loans are excluded)
                $calculatedAmount = isset($validated['calculated_charge_amount'])
                    ? (float) $validated['calculated_charge_amount']
                    : collect($validatedItems)
                        ->filter(fn ($item) => ($item['transfer_type'] ?? 'permanent') === 'permanent')
                        ->sum(function ($item) {
                            return ($item['item']->price ?? 0) * $item['quantity'];
                        });

                // Always set calculated_charge_amount for both sender and receiver-initiated transfers
                $pricingConfig['calculated_charge_amount'] = $calculatedAmount;

                // Price override is ONLY allowed for sender-initiated transfers
                if ($initiatorIsSender && ($validated['charge_applied'] ?? false)) {
                    // Check if sender provided an override price
                    if (isset($validated['override_charge_amount']) && $validated['override_charge_amount'] !== null) {
                        $overrideAmount = (float) $validated['override_charge_amount'];
                        if (abs($overrideAmount - $calculatedAmount) > 0.01) {
                            // Price was overridden - receiver must approve the new price
                            $pricingConfig['override_charge_amount'] = $overrideAmount;
                            $pricingConfig['price_overridden'] = true;
                            $pricingConfig['price_overridden_by_user_id'] = $request->user()->id;
                            $pricingConfig['price_overridden_at'] = now();
                            // Receiver must approve the price override - do NOT auto-approve
                            $pricingConfig['awaiting_price_override_approval'] = true;
                            $pricingConfig['price_override_approved'] = false;
                        }
                    }
                }

                if ($requireApproval) {
                    // Require approval from the other party
                    $transfer = Transfer::create(array_merge([
                        'source_location_id' => $sourceLocationId,
                        'destination_location_id' => $destinationLocationId,
                        'status' => 'pending',
                        'quantity_requested' => $totalQuantity,
                        'requested_by_user_id' => $request->user()->id,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => true,
                        'charge_applied' => $validated['charge_applied'] ?? false,
                        // Initiator auto-approves
                        'sender_approved_at' => $initiatorIsSender ? now() : null,
                        'sender_approved_by_user_id' => $initiatorIsSender ? $request->user()->id : null,
                        'receiver_approved_at' => $initiatorIsSender ? null : now(),
                        'receiver_approved_by_user_id' => $initiatorIsSender ? null : $request->user()->id,
                    ], $receiptConfig, $pricingConfig));

                    $successMessage = $initiatorIsSender
                        ? 'Transfer created! Waiting for the receiver to approve.'
                        : 'Transfer request created! Waiting for the sender to approve.';
                } else {
                    // Neither location requires approval - auto-approve immediately
                    $transfer = Transfer::create(array_merge([
                        'source_location_id' => $sourceLocationId,
                        'destination_location_id' => $destinationLocationId,
                        'status' => 'approved',
                        'quantity_requested' => $totalQuantity,
                        'quantity_approved' => $totalQuantity,
                        'requested_by_user_id' => $request->user()->id,
                        'approved_by_user_id' => $request->user()->id,
                        'notes' => $validated['notes'] ?? null,
                        'is_trusted_transfer' => true,
                        'charge_applied' => $validated['charge_applied'] ?? false,
                        'sender_approved_at' => now(),
                        'sender_approved_by_user_id' => $request->user()->id,
                        'receiver_approved_at' => now(),
                        'receiver_approved_by_user_id' => $request->user()->id,
                    ], $receiptConfig, $pricingConfig));

                    $successMessage = 'Transfer auto-approved! The destination can now receive the items.';
                }

                // Create transfer items for each item
                foreach ($validatedItems as $validatedItem) {
                    $transferItemData = [
                        'transfer_id' => $transfer->id,
                        'source_item_id' => $validatedItem['item']->id,
                        'quantity' => $validatedItem['quantity'],
                        'transfer_type' => $validatedItem['transfer_type'],
                        'expected_return_at' => $validatedItem['expected_return_at'],
                    ];

                    // Add per-item receipt configuration if provided
                    if ($validatedItem['completion_option']) {
                        $transferItemData['completion_option'] = $validatedItem['completion_option'];
                        $transferItemData['merge_with_item_id'] = $validatedItem['merge_with_item_id'];
                        $transferItemData['new_item_name'] = $validatedItem['new_item_name'];
                        $transferItemData['new_item_sku'] = $validatedItem['new_item_sku'];
                        $transferItemData['new_item_price'] = $validatedItem['new_item_price'];
                        $transferItemData['new_item_notes'] = $validatedItem['new_item_notes'];
                        $transferItemData['receipt_configured_at'] = now();
                    }

                    // If auto-approved, set quantity_approved
                    if (!$requireApproval) {
                        $transferItemData['quantity_approved'] = $validatedItem['quantity'];
                    }

                    TransferItem::create($transferItemData);

                    // Log history for each item
                    ItemHistory::log(
                        $validatedItem['item'],
                        'transfer_requested',
                        $request->user(),
                        null,
                        $requireApproval
                            ? "Trusted transfer created, awaiting approval from " . ($initiatorIsSender ? $destinationLocation->name : $sourceLocation->name) . " (Transfer #{$transfer->id})"
                            : "Trusted transfer auto-approved to {$destinationLocation->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // If transfer is auto-approved, apply trust charge and adjust inventory immediately
                if (!$requireApproval) {
                    $transfer->refresh();
                    $this->applyTrustChargeOnApproval($transfer, $request->user());
                    $this->adjustInventoryOnApproval($transfer, $request->user());

                    // If receipt is pre-configured, complete it immediately
                    if ($transfer->hasReceiptConfiguration()) {
                        $this->autoCompleteWithConfiguration($transfer, $request->user());
                        $transfer->refresh();
                        $successMessage = 'Transfer created and completed successfully!';
                    }
                }

                $itemCount = count($validatedItems);
                if ($itemCount > 1) {
                    $successMessage = str_replace('Transfer', "Transfer with {$itemCount} items", $successMessage);
                }

                // Send approval notifications if required
                if ($requireApproval) {
                    // Determine who needs to approve
                    // Initiator is auto-approved, so notify the other party
                    if ($initiatorIsSender && !$transfer->receiver_approved_at) {
                        // Sender initiated, notify receiver (destination)
                        $this->sendApprovalNotification($transfer, 'receiver');
                    } elseif ($initiatorIsReceiver && !$transfer->sender_approved_at) {
                        // Receiver initiated, notify sender (source)
                        $this->sendApprovalNotification($transfer, 'sender');
                    }
                }
            }

            DB::commit();

            // For receiver-initiated ad-hoc transfers, the receiver should NOT be taken to configure-receipt
            // because there's no item yet - the sender must join first, select an item, and approve.
            // Only sender-initiated ad-hoc transfers (where the receiver joins an existing transfer with an item)
            // should go to configure-receipt.
            //
            // So we always redirect to the show page after creating a transfer.
            // The show page will display the pairing link for ad-hoc transfers.
            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to create transfer', ['exception' => $e, 'location_id' => $location->id]);
            return back()->withErrors(['error' => 'Failed to create transfer. Please try again.']);
        }
    }

    /**
     * Dedicated receipt configuration step for destination users.
     * Supports multiple items per transfer.
     */
    public function configureReceipt(Location $location, Transfer $transfer): Response|\Illuminate\Http\RedirectResponse
    {
        Gate::authorize('manageInventory', $location);

        // Must involve this location
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;
        if (!$involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy.locations',
            'approvedBy',
            'senderApprovedBy',
            'receiverApprovedBy',
            'transferItems.sourceItem',
            'transferItems.mergeWithItem',
        ]);

        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = auth()->user()->isAdmin();

        // Only destination (or admin) can configure receipt
        if (!$isDestination && !$isGlobalAdmin) {
            abort(403, 'Only the destination location can configure receipt settings.');
        }

        // Do not allow on terminal states
        if (in_array($transfer->status, ['completed', 'cancelled', 'rejected'])) {
            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('info', 'This transfer is not configurable in its current state.');
        }

        // For ad-hoc transfers, enforce workflow constraints
        if (!$transfer->is_trusted_transfer) {
            // Check if sender has joined
            if (!$transfer->source_location_id) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to join via the pairing link. You can configure receipt settings after they join.');
            }

            // Check if any source items exist
            $hasSourceItems = $transfer->transferItems->contains(fn ($ti) => $ti->source_item_id !== null);
            if (!$hasSourceItems) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to select items. You can configure receipt settings after they select items.');
            }

            // Determine if this is sender-initiated or receiver-initiated
            $isSenderInitiated = false;
            if ($transfer->requestedBy && $transfer->requestedBy->locations) {
                if ($transfer->source_location_id) {
                    $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
                }
            }

            // For receiver-initiated transfers, sender must have approved before receiver can configure
            if (!$isSenderInitiated && !$transfer->sender_approved_at) {
                return redirect()->route('locations.transfers.show', [$location, $transfer])
                    ->with('info', 'Waiting for the sender to approve. You can configure receipt settings after they approve.');
            }
        }

        // Get all destination items for manual selection (with vendor item numbers for search)
        $destinationItems = $this->getDestinationItemsWithVendors($location->id);

        // Build per-item data with suggested matches
        $itemsWithSuggestions = [];
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            $suggestedMatch = null;

            if ($sourceItem) {
                // Find suggested match for this specific item
                $matchedItems = Item::findMatchesFor($sourceItem, $location->id);
                if ($matchedItems->isNotEmpty()) {
                    $best = $matchedItems->first();
                    if ($best->confidence >= 50) {
                        $suggestedMatch = [
                            'id' => $best->id,
                            'name' => $best->name,
                            'sku' => $best->sku,
                            'quantity_on_hand' => $best->quantity_on_hand,
                            'confidence' => $best->confidence,
                            'price' => $best->price,
                        ];
                    }
                }
            }

            $itemsWithSuggestions[] = [
                'id' => $transferItem->id,
                'source_item_id' => $transferItem->source_item_id,
                'source_item' => $sourceItem ? [
                    'id' => $sourceItem->id,
                    'name' => $sourceItem->name,
                    'sku' => $sourceItem->sku,
                    'price' => $sourceItem->price,
                ] : null,
                'quantity' => $transferItem->quantity,
                'quantity_approved' => $transferItem->quantity_approved,
                // Existing configuration (if any)
                'completion_option' => $transferItem->completion_option,
                'merge_with_item_id' => $transferItem->merge_with_item_id,
                'merge_with_item' => $transferItem->mergeWithItem ? [
                    'id' => $transferItem->mergeWithItem->id,
                    'name' => $transferItem->mergeWithItem->name,
                    'sku' => $transferItem->mergeWithItem->sku,
                ] : null,
                'new_item_name' => $transferItem->new_item_name,
                'new_item_sku' => $transferItem->new_item_sku,
                'new_item_price' => $transferItem->new_item_price,
                'new_item_notes' => $transferItem->new_item_notes,
                'receipt_configured_at' => $transferItem->receipt_configured_at,
                // Suggested match for this item
                'suggested_match' => $suggestedMatch,
            ];
        }

        // Add join_url to transfer if it has a join_token
        $transferData = $transfer->toArray();
        if ($transfer->join_token) {
            $transferData['join_url'] = $transfer->getJoinUrl();
        }

        // For backward compatibility, also pass the first item's data as sourceItem/suggestedMatch
        $firstItem = $itemsWithSuggestions[0] ?? null;

        return Inertia::render('Locations/Transfers/ConfigureReceipt', [
            'location' => $location,
            'transfer' => $transferData,
            'destinationItems' => $destinationItems,
            // Per-item data for multi-item support
            'transferItems' => $itemsWithSuggestions,
            // Legacy single-item props for backward compatibility
            'suggestedMatch' => $firstItem['suggested_match'] ?? null,
            'sourceItem' => $firstItem['source_item'] ?? null,
        ]);
    }

    /**
     * Display the specified transfer.
     */
    public function show(Request $request, Location $location, Transfer $transfer): Response
    {
        Gate::authorize('viewTransfers', $location);

        // Verify transfer involves this location
        // For ad-hoc transfers, one location may be null (awaiting pairing code)
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;

        if (!$involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy.locations',
            'approvedBy',
            'senderApprovedBy',
            'receiverApprovedBy',
            'transferItems.sourceItem',
            'transferItems.destinationItem',
        ]);

        // Get destination location items for merge option (only if this is the destination)
        // Load merge options in these scenarios:
        // 1. Transfer is approved (both parties approved) - receiver can complete
        // 2. Transfer is pending but receiver has approved - receiver can configure settings for later
        // 3. Transfer is pending and source item exists - receiver needs to see options before approving
        $destinationItems = [];
        $suggestedMatch = null;
        $transferItemsData = [];
        $isDestination = $transfer->destination_location_id === $location->id;
        $receiverHasApproved = $transfer->receiver_approved_at !== null;
        $sourceItem = $transfer->transferItems->first()?->sourceItem;

        // Load merge options if:
        // - User is at destination location, AND
        // - Source item exists (sender has joined for receiver-initiated, or transfer was created for sender-initiated), AND
        // - Transfer is not rejected/cancelled/completed
        $canConfigureMergeSettings = $isDestination &&
            $sourceItem &&
            in_array($transfer->status, ['pending', 'approved']);

        if ($canConfigureMergeSettings) {
            // Get all destination items for manual selection (with vendor item numbers for search)
            $destinationItems = $this->getDestinationItemsWithVendors($location->id);

            // Build per-item data with suggested matches
            foreach ($transfer->transferItems as $transferItem) {
                $itemSourceItem = $transferItem->sourceItem;
                $itemSuggestedMatch = null;

                if ($itemSourceItem) {
                    // Find potential matches with confidence scoring
                    $matchedItems = Item::findMatchesFor($itemSourceItem, $location->id);

                    // Get the best match (highest confidence)
                    if ($matchedItems->isNotEmpty()) {
                        $bestMatch = $matchedItems->first();
                        // Only suggest if confidence is >= 50
                        if ($bestMatch->confidence >= 50) {
                            $itemSuggestedMatch = [
                                'id' => $bestMatch->id,
                                'name' => $bestMatch->name,
                                'sku' => $bestMatch->sku,
                                'quantity_on_hand' => $bestMatch->quantity_on_hand,
                                'confidence' => $bestMatch->confidence,
                                'price' => $bestMatch->price,
                            ];
                        }
                    }
                }

                $transferItemsData[] = [
                    'id' => $transferItem->id,
                    'source_item' => $itemSourceItem ? [
                        'id' => $itemSourceItem->id,
                        'name' => $itemSourceItem->name,
                        'sku' => $itemSourceItem->sku,
                        'price' => $itemSourceItem->price,
                        'quantity_on_hand' => $itemSourceItem->quantity_on_hand,
                        'notes' => $itemSourceItem->notes,
                    ] : null,
                    'quantity' => $transferItem->quantity,
                    'quantity_approved' => $transferItem->quantity_approved,
                    'completion_option' => $transferItem->completion_option,
                    'merge_with_item_id' => $transferItem->merge_with_item_id,
                    'new_item_name' => $transferItem->new_item_name,
                    'new_item_sku' => $transferItem->new_item_sku,
                    'new_item_price' => $transferItem->new_item_price,
                    'new_item_notes' => $transferItem->new_item_notes,
                    'receipt_configured_at' => $transferItem->receipt_configured_at,
                    'suggested_match' => $itemSuggestedMatch,
                ];
            }

            // For backward compatibility, set suggestedMatch from first item
            if (!empty($transferItemsData) && $transferItemsData[0]['suggested_match']) {
                $suggestedMatch = $transferItemsData[0]['suggested_match'];
            }
        }

        // Determine permissions
        $isSource = $transfer->source_location_id === $location->id;
        // $isDestination already defined above for merge settings logic
        $isGlobalAdmin = auth()->user()->isAdmin();
        $canManageInventory = Gate::allows('manageInventory', $location);

        // Get trust account balance from the current location's perspective
        $otherLocationId = $isSource ? $transfer->destination_location_id : $transfer->source_location_id;
        $otherLocationName = $isSource
            ? ($transfer->destinationLocation?->name ?? 'Awaiting pairing')
            : ($transfer->sourceLocation?->name ?? 'Awaiting pairing');

        $trustAccountBalance = null;
        if ($otherLocationId) {
            $trustRelationship = \App\Models\TrustRelationship::where(function ($q) use ($location, $otherLocationId) {
                $q->where('requester_location_id', $location->id)
                  ->where('requested_location_id', $otherLocationId);
            })->orWhere(function ($q) use ($location, $otherLocationId) {
                $q->where('requester_location_id', $otherLocationId)
                  ->where('requested_location_id', $location->id);
            })->where('status', 'approved')->whereNull('revoked_at')->first();

            if ($trustRelationship) {
                $trustAccountBalance = $trustRelationship->getBalanceForLocation($location->id);
            }
        }

        // Calculate total transfer value - use effective charge amount if set, otherwise calculate from items
        // This ensures the UI shows the correct price (including any price overrides)
        if ($transfer->charge_amount !== null) {
            // Use the final charge_amount if set (includes approved overrides)
            $transferValue = (float) $transfer->charge_amount;
        } elseif ($transfer->price_overridden && $transfer->override_charge_amount !== null) {
            // Use override if set (even if not yet approved)
            $transferValue = (float) $transfer->override_charge_amount;
        } elseif ($transfer->calculated_charge_amount !== null) {
            // Use pre-calculated amount if available
            $transferValue = (float) $transfer->calculated_charge_amount;
        } else {
            // Fall back to calculating from items (only permanent transfers, not loans)
            $transferValue = 0;
            foreach ($transfer->transferItems as $transferItem) {
                // Skip loan items - they are not charged since they will be returned
                if ($transferItem->transfer_type === 'loan') {
                    continue;
                }
                $itemPrice = $transferItem->sourceItem?->price ?? 0;
                // Use item-level quantity, not transfer-level quantity
                $quantity = $transferItem->quantity_approved ?? $transferItem->quantity;
                $transferValue += $itemPrice * $quantity;
            }
        }

        // Determine approval permissions based on transfer status
        // For trusted transfers, the initiator auto-approves, and the other party may need to approve
        // For ad-hoc transfers, dual approval is required
        if ($transfer->status === 'pending' && $canManageInventory) {
            // The user can approve as sender if they are at source and sender hasn't approved yet
            // For ad-hoc transfers, also require that the receiver has joined (destination_location_id is set)
            $canSenderApprove = $isSource && !$transfer->sender_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->destination_location_id !== null);

            // The user can approve as receiver if they are at destination and receiver hasn't approved yet
            // For ad-hoc transfers, also require that the sender has joined (source_location_id is set)
            $canReceiverApprove = $isDestination && !$transfer->receiver_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->source_location_id !== null);
        } else {
            $canSenderApprove = false;
            $canReceiverApprove = false;
        }
        $canApprove = false; // Legacy single approval not used

        // Destination can cancel pending, source can cancel approved, admin can cancel any
        $canCancel = $canManageInventory && in_array($transfer->status, ['pending', 'approved']) && (
            $isGlobalAdmin ||
            ($isDestination && $transfer->status === 'pending') ||
            ($isSource && $transfer->status === 'approved')
        );

        // Destination can configure merge settings (and complete) in these scenarios:
        // 1. Transfer is approved (both parties approved) - can complete the transfer
        // 2. Transfer is pending but receiver has approved - can configure merge settings for later completion
        // 3. For SENDER-INITIATED transfers: receiver can configure before approving (parallel workflow)
        //    - Sender-initiated: source_location_id is set initially, destination_location_id is null (awaiting receiver)
        //    - In this case, receiver can configure as soon as source item exists
        // 4. For RECEIVER-INITIATED transfers: receiver can only configure AFTER sender approves (sequential workflow)
        //    - Receiver-initiated: destination_location_id is set initially, source_location_id is null (awaiting sender)
        //    - In this case, receiver must wait for sender_approved_at before configuring

        // Determine if this is sender-initiated or receiver-initiated based on which location was set first
        // We can infer this from the requestedBy user's location relationship
        $isSenderInitiated = false;
        if ($transfer->requestedBy && $transfer->requestedBy->locations) {
            // If requestedBy user is from source location, it's sender-initiated
            // If requestedBy user is from destination location, it's receiver-initiated
            if ($transfer->source_location_id) {
                $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
            } elseif ($transfer->destination_location_id) {
                // If source is null but destination is set, it's receiver-initiated
                $isSenderInitiated = false;
            }
        }

        $canComplete = $canManageInventory && ($isDestination || $isGlobalAdmin) && (
            $transfer->status === 'approved' ||
            ($transfer->status === 'pending' && $receiverHasApproved) ||
            // For sender-initiated: allow configuration as soon as source item exists (parallel workflow)
            ($transfer->status === 'pending' && $isSenderInitiated && $sourceItem) ||
            // For receiver-initiated: only allow configuration after sender approves (sequential workflow)
            ($transfer->status === 'pending' && !$isSenderInitiated && $transfer->sender_approved_at && $sourceItem)
        );

        // Add join_url to transfer if it has a join_token
        $transferData = $transfer->toArray();
        if ($transfer->join_token) {
            $transferData['join_url'] = $transfer->getJoinUrl();
        }

        // Get sender's charge setting for trusted transfers
        $senderChargeSetting = null;
        if ($transfer->is_trusted_transfer && $transfer->source_location_id && $transfer->destination_location_id) {
            $trustRelationship = \App\Models\TrustRelationship::where(function ($q) use ($transfer) {
                $q->where('requester_location_id', $transfer->source_location_id)
                  ->where('requested_location_id', $transfer->destination_location_id);
            })->orWhere(function ($q) use ($transfer) {
                $q->where('requester_location_id', $transfer->destination_location_id)
                  ->where('requested_location_id', $transfer->source_location_id);
            })->where('status', 'approved')->whereNull('revoked_at')->first();

            if ($trustRelationship) {
                $senderChargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);
            }
        }

        // Pricing confirmation data
        $calculatedPrice = $transfer->calculateTotalValue();
        $effectivePrice = $transfer->getEffectiveChargeAmount();
        $priceDifference = $transfer->getPriceDifference();
        $isReceiverInitiated = $transfer->isReceiverInitiated();

        // Can the receiver approve/reject a price override?
        $canApprovePriceOverride = $isDestination && $canManageInventory &&
            $transfer->awaiting_price_override_approval &&
            $transfer->status === 'pending';

        // Should pricing be enabled for this transfer?
        // Pricing is enabled if: trusted transfer AND charge setting is 'always' or 'ask'
        $pricingEnabled = $transfer->is_trusted_transfer &&
            $senderChargeSetting &&
            in_array($senderChargeSetting, ['always', 'ask']);

        return Inertia::render('Locations/Transfers/Show', [
            'location' => $location,
            'transfer' => $transferData,
            'destinationItems' => $destinationItems,
            'suggestedMatch' => $suggestedMatch,
            'transferItemsData' => $transferItemsData,
            'trustAccountBalance' => $trustAccountBalance,
            'otherLocationName' => $otherLocationName,
            'transferValue' => $transferValue,
            'senderChargeSetting' => $senderChargeSetting,
            'canApprove' => $canApprove,
            'canSenderApprove' => $canSenderApprove,
            'canReceiverApprove' => $canReceiverApprove,
            'canCancel' => $canCancel,
            'canComplete' => $canComplete,
            'isSource' => $isSource,
            'isDestination' => $isDestination,
            'isGlobalAdmin' => $isGlobalAdmin,
            // Pricing confirmation data
            'calculatedPrice' => $calculatedPrice,
            'effectivePrice' => $effectivePrice,
            'priceDifference' => $priceDifference,
            'isReceiverInitiated' => $isReceiverInitiated,
            'canApprovePriceOverride' => $canApprovePriceOverride,
            'pricingEnabled' => $pricingEnabled,
            // Return URL for back button (preserves filter state)
            'returnUrl' => $request->query('returnUrl', route('locations.transfers.index', $location->id)),
        ]);
    }

    /**
     * Export a completed transfer as a PDF invoice.
     */
    public function exportPdf(Location $location, Transfer $transfer)
    {
        Gate::authorize('viewTransfers', $location);

        // Verify transfer involves this location
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;

        if (!$involvesLocation) {
            abort(403, 'This transfer does not involve your location.');
        }

        // Only allow PDF export for completed transfers
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'PDF export is only available for completed transfers.']);
        }

        // Load necessary relationships
        $transfer->load([
            'sourceLocation',
            'destinationLocation',
            'requestedBy',
            'transferItems.sourceItem',
            'transferItems.destinationItem',
        ]);

        // Calculate transfer value (only permanent items)
        $transferValue = $transfer->calculateTotalValue();

        // Get the name of the user exporting the PDF
        $exportedBy = auth()->user()->name;

        // Generate PDF using dompdf
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('transfers.pdf-invoice', [
            'transfer' => $transfer,
            'transferValue' => $transferValue,
            'exportedBy' => $exportedBy,
        ]);

        // Set paper size and orientation
        $pdf->setPaper('letter', 'portrait');

        // Download the PDF with a descriptive filename
        $filename = sprintf(
            'transfer-%d-%s.pdf',
            $transfer->id,
            now()->format('Y-m-d')
        );

        return $pdf->download($filename);
    }

    /**
     * Approve a transfer (with optional partial approval) - for trusted transfers.
     */
    public function approve(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Source location can approve, or global admin can approve from either side
        $isSource = $transfer->source_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        if (!$isSource && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the source location can approve transfers.']);
        }

        // Verify transfer is pending
        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        $validated = $request->validate([
            'quantity_approved' => 'required|integer|min:1|max:' . $transfer->quantity_requested,
        ]);

        DB::beginTransaction();
        try {
            // Validate availability INSIDE transaction to prevent race conditions
            // Lock the source item row to ensure consistent reads
            $transferItem = $transfer->transferItems->first();
            $sourceItem = Item::lockForUpdate()->find($transferItem->source_item_id);
            $availableQty = $sourceItem->getAvailableQuantityExcludingTransfer($transfer->id);
            if ($availableQty < $validated['quantity_approved']) {
                DB::rollBack();
                return back()->withErrors(['quantity_approved' => "Cannot approve {$validated['quantity_approved']} units. Only {$availableQty} units available in stock."]);
            }

            // Update transfer
            $transfer->update([
                'status' => 'approved',
                'quantity_approved' => $validated['quantity_approved'],
                'approved_by_user_id' => $request->user()->id,
            ]);

            // Update transfer items with approved quantity
            foreach ($transfer->transferItems as $transferItem) {
                $transferItem->update([
                    'quantity' => $validated['quantity_approved'],
                    'quantity_approved' => $validated['quantity_approved'],
                ]);
            }

            // Refresh to get updated status
            $transfer->refresh();

            // Apply trust charge now that transfer is approved
            $this->applyTrustChargeOnApproval($transfer, $request->user());

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_approved',
                $request->user(),
                null,
                "Transfer approved by {$location->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id, 'quantity_approved' => $validated['quantity_approved']]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Transfer approved successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }



    /**
     * Auto-complete a transfer using pre-configured receipt settings.
     * This is called when both parties have approved and receipt configuration exists.
     */
    private function autoCompleteWithConfiguration(Transfer $transfer, \App\Models\User $user)
    {
        if (!$transfer->hasReceiptConfiguration()) {
            throw new \Exception('Transfer does not have receipt configuration.');
        }

        $destinationLocation = $transfer->destinationLocation;
        $totalTransferValue = 0;
        $itemsProcessed = 0;

        // Process each transfer item with its own receipt configuration
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            if (!$sourceItem) {
                continue;
            }

            // Get per-item config (fallback to transfer-level for backward compatibility)
            $completionOption = $transferItem->completion_option ?? $transfer->completion_option;
            $mergeWithItemId = $transferItem->merge_with_item_id ?? $transfer->merge_with_item_id;
            $newItemName = $transferItem->new_item_name ?? $transfer->new_item_name;
            $newItemSku = $transferItem->new_item_sku ?? $transfer->new_item_sku;
            $newItemPrice = $transferItem->new_item_price ?? $transfer->new_item_price;
            $newItemNotes = $transferItem->new_item_notes ?? $transfer->new_item_notes;

            $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
            $isLoan = $transferItem->isLoan();

            // For permanent transfers, quantity was already reduced from source item at approval stage
            // (when transfer went through normal approval workflow).
            // However, if transfer was created directly as approved (e.g., in tests), the approval
            // timestamps won't be set, so we need to adjust inventory here as a fallback.
            // For loans, we do NOT reduce quantity_on_hand - the item stays at source
            // but will be tracked as "checked out" via ItemCheckout.
            $needsInventoryAdjustment = !$isLoan &&
                (!$transfer->sender_approved_at && !$transfer->receiver_approved_at);

            if ($needsInventoryAdjustment) {
                $sourceItem->adjustQuantity(-$quantityApproved, 'Transferred to ' . $destinationLocation->name);
                $sourceItem->checkAndNotifyLowStock();
            }

            if ($isLoan) {
                // For loans, create checkout at SOURCE to track items loaned to destination
                $sourceCheckout = $sourceItem->checkouts()->create([
                    'user_id' => $request->user()->id,
                    'borrowing_location_id' => $destinationLocation->id,
                    'transfer_item_id' => $transferItem->id,
                    'quantity' => $quantityApproved,
                    'checked_out_at' => now(),
                    'expected_return_at' => $transferItem->expected_return_at,
                    'notes' => "Loan transfer #{$transfer->id} to {$destinationLocation->name}",
                ]);

                // Log history for the source checkout/loan
                ItemHistory::log(
                    $sourceItem,
                    'checkout',
                    $request->user(),
                    -$quantityApproved,
                    "Loan to {$destinationLocation->name} (Transfer #{$transfer->id})",
                    ['checkout_id' => $sourceCheckout->id, 'transfer_id' => $transfer->id]
                );
            }

            // Variable to store the destination item (created or merged)
            $destinationItem = null;

            if ($completionOption === 'create_new') {
                // Create new item at destination
                $destinationItem = $destinationLocation->items()->create([
                    'name' => $newItemName ?? $sourceItem->name,
                    'sku' => $newItemSku ?? $sourceItem->sku,
                    'price' => $newItemPrice ?? $sourceItem->price,
                    'quantity_on_hand' => $quantityApproved,
                    'restock_threshold' => null, // Location-specific - destination should set their own threshold
                    'consumable' => $sourceItem->consumable,
                    'notes' => $newItemNotes ?? $sourceItem->notes,
                    'storage_location' => $sourceItem->storage_location,
                    'custom_field_values' => $sourceItem->custom_field_values,
                ]);

                // Copy categories
                $destinationItem->categories()->attach($sourceItem->categories->pluck('id'));

                // Copy vendor associations
                foreach ($sourceItem->vendors as $vendor) {
                    $destinationItem->vendors()->attach($vendor->id, [
                        'item_number' => $vendor->pivot->item_number,
                        'product_link' => $vendor->pivot->product_link,
                        'preference' => $vendor->pivot->preference,
                    ]);
                }

                // Note: Storage locations are NOT copied because they are location-specific.
                // The destination location should assign their own storage locations to the new item.
                // Matching storage locations by name could be done, but would require destination location
                // to have identically-named storage locations, which is unlikely.

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $destinationItem->id,
                    'merged' => false,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => null,
                ]);

                // Log history
                ItemHistory::log(
                    $destinationItem,
                    'created',
                    $user,
                    $quantityApproved,
                    "Created from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            } elseif ($mergeWithItemId) {
                // Merge with existing item
                $destinationItem = Item::findOrFail($mergeWithItemId);

                // Verify item belongs to destination location
                if ($destinationItem->location_id !== $destinationLocation->id) {
                    throw new \Exception("Target item '{$destinationItem->name}' does not belong to the destination location.");
                }

                // Increase quantity of existing item
                $destinationItem->adjustQuantity($quantityApproved, "Merged from transfer from {$transfer->sourceLocation->name}");

                // Update transfer item with item names for traceability
                $transferItem->update([
                    'destination_item_id' => $destinationItem->id,
                    'merged' => true,
                    'source_item_name' => $sourceItem->name,
                    'destination_item_name' => $destinationItem->name,
                ]);

                // Log history
                ItemHistory::log(
                    $destinationItem,
                    'quantity_adjusted',
                    $user,
                    $quantityApproved,
                    "Merged from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                );
            }

            // For loans, create checkout at DESTINATION to indicate items need to be returned to source
            // This is a tracking-only checkout - it doesn't reduce available quantity
            if ($isLoan && $destinationItem) {
                $destCheckout = $destinationItem->checkouts()->create([
                    'user_id' => $request->user()->id,
                    'borrowing_location_id' => $transfer->source_location_id, // Source is the "lender"
                    'transfer_item_id' => $transferItem->id,
                    'quantity' => $quantityApproved,
                    'checked_out_at' => now(),
                    'expected_return_at' => $transferItem->expected_return_at,
                    'notes' => "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - needs to be returned",
                    'is_tracking_only' => true, // Tracking only - borrowed items remain fully available
                ]);

                // Log history for the destination checkout (no quantity change since it's tracking-only)
                ItemHistory::log(
                    $destinationItem,
                    'checkout',
                    $request->user(),
                    0, // No quantity change - tracking only
                    "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - tracking only",
                    ['checkout_id' => $destCheckout->id, 'transfer_id' => $transfer->id, 'is_tracking_only' => true]
                );
            }

            // Log history for source item
            // Only log quantity change if inventory was actually adjusted at completion
            // (i.e., if it wasn't already adjusted at approval stage)
            $quantityChange = $needsInventoryAdjustment ? -$quantityApproved : 0;
            ItemHistory::log(
                $sourceItem,
                'transferred',
                $user,
                $quantityChange,
                "Transferred to {$destinationLocation->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id]
            );

            // Calculate the transfer value for this item
            $itemValue = ($sourceItem->price ?? 0) * $quantityApproved;
            $totalTransferValue += $itemValue;
            $itemsProcessed++;
        }

        // Update transfer status to completed
        $transfer->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        // Handle trust relationship balance and charging
        // Skip if charge has already been applied (e.g., at approval time)
        if (!$transfer->trust_relationship_transaction_id) {
            // Use the confirmed/overridden charge_amount if set, otherwise fall back to calculated value
            $effectiveChargeAmount = $transfer->charge_amount ?? $transfer->getEffectiveChargeAmount();

            if ($effectiveChargeAmount > 0 || $totalTransferValue > 0) {
                $trustRelationship = \App\Models\TrustRelationship::where(function ($query) use ($transfer) {
                    $query->where('requester_location_id', $transfer->source_location_id)
                        ->where('requested_location_id', $transfer->destination_location_id);
                })
                    ->orWhere(function ($query) use ($transfer) {
                        $query->where('requester_location_id', $transfer->destination_location_id)
                            ->where('requested_location_id', $transfer->source_location_id);
                    })
                    ->where('status', 'approved')
                    ->whereNull('revoked_at')
                    ->first();

                if ($trustRelationship) {
                    // Check charge setting for the sender (source location)
                    $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

                    // Determine if we should apply charge
                    $shouldCharge = false;
                    if ($chargeSetting === 'always') {
                        $shouldCharge = true;
                    } elseif ($chargeSetting === 'ask') {
                        // Check if charge_applied was set during transfer creation
                        $shouldCharge = $transfer->charge_applied ?? false;
                    }
                    // If 'never', shouldCharge remains false

                    // Use the effective charge amount (overridden or calculated from pricing workflow)
                    // Only fall back to item-calculated totalTransferValue if no pricing workflow was used
                    $chargeAmount = $effectiveChargeAmount > 0 ? $effectiveChargeAmount : $totalTransferValue;

                    if ($shouldCharge && $chargeAmount > 0) {
                        $itemText = $itemsProcessed > 1 ? "{$itemsProcessed} items" : "1 item";

                        try {
                            // Source location credits the relationship (destination owes them)
                            $transaction = $trustRelationship->credit(
                                $chargeAmount,
                                $user,
                                $transfer->sourceLocation,
                                "Transfer #{$transfer->id}: {$itemText} to {$destinationLocation->name}",
                                $transfer
                            );

                            // Link the transfer to the transaction
                            // Only update charge_amount if not already set by pricing workflow
                            $updateData = [
                                'trust_relationship_transaction_id' => $transaction->id,
                                'charge_applied' => true,
                            ];
                            if (!$transfer->charge_amount) {
                                $updateData['charge_amount'] = $chargeAmount;
                            }
                            $transfer->update($updateData);
                        } catch (\Exception $e) {
                            // Log error but don't fail the transfer
                            \Log::error("Failed to apply trust charge for transfer #{$transfer->id}: " . $e->getMessage());
                        }
                    }
                }
            }
        }
    }

    /**
     * Sender approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     * Now includes price confirmation workflow.
     */
    public function senderApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->source_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the source location can provide sender approval.']);
        }

        if ($transfer->sender_approved_at) {
            return back()->withErrors(['error' => 'Sender has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->destination_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the receiver has joined via the pairing link.']);
        }

        // Validate that the requested quantity is still available for all items
        // Exclude the current transfer from the pending count to avoid circular dependency
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            if ($sourceItem) {
                $availableQty = $sourceItem->getAvailableQuantityExcludingTransfer($transfer->id);
                if ($availableQty < $transferItem->quantity) {
                    return back()->withErrors(['error' => "Cannot approve transfer. Item '{$sourceItem->name}' has only {$availableQty} units available, but {$transferItem->quantity} requested."]);
                }
            }
        }

        // Validate charge_applied and price confirmation fields
        $validated = $request->validate([
            'charge_applied' => 'nullable|boolean',
            'confirm_calculated_price' => 'nullable|boolean',
            'override_price' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $updateData = [
                'sender_approved_at' => now(),
                'sender_approved_by_user_id' => $request->user()->id,
            ];

            // Update charge_applied if provided
            if (isset($validated['charge_applied'])) {
                $updateData['charge_applied'] = $validated['charge_applied'];
            }

            // Handle price confirmation workflow
            $calculatedPrice = $transfer->calculateTotalValue();
            $updateData['calculated_charge_amount'] = $calculatedPrice;

            // Check if price was overridden
            $overridePrice = isset($validated['override_price']) ? (float) $validated['override_price'] : null;
            $priceWasOverridden = $overridePrice !== null && abs($overridePrice - $calculatedPrice) > 0.01;

            // Debug logging for price override workflow
            \Log::info('Sender approve - price workflow', [
                'transfer_id' => $transfer->id,
                'override_price' => $overridePrice,
                'calculated_price' => $calculatedPrice,
                'price_was_overridden' => $priceWasOverridden,
                'is_receiver_initiated' => $transfer->isReceiverInitiated(),
                'requested_by_user_id' => $transfer->requested_by_user_id,
                'source_location_id' => $transfer->source_location_id,
                'destination_location_id' => $transfer->destination_location_id,
            ]);

            if ($priceWasOverridden) {
                $updateData['override_charge_amount'] = $overridePrice;
                $updateData['price_overridden'] = true;
                $updateData['price_overridden_by_user_id'] = $request->user()->id;
                $updateData['price_overridden_at'] = now();

                // Check if receiver-initiated transfer - requires receiver approval for price override
                $isReceiverInitiated = $transfer->isReceiverInitiated();
                \Log::info('Sender approve - receiver initiated check', [
                    'transfer_id' => $transfer->id,
                    'is_receiver_initiated' => $isReceiverInitiated,
                    'will_await_price_override_approval' => $isReceiverInitiated,
                ]);

                if ($isReceiverInitiated) {
                    $updateData['awaiting_price_override_approval'] = true;
                }

                // Log price override event
                $sourceItem = $transfer->transferItems->first()->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_price_overridden',
                        $request->user(),
                        null,
                        "Transfer price overridden from \${$calculatedPrice} to \${$overridePrice} (Transfer #{$transfer->id})",
                        [
                            'transfer_id' => $transfer->id,
                            'calculated_price' => $calculatedPrice,
                            'override_price' => $overridePrice,
                        ]
                    );
                }
            } else {
                // Price confirmed as calculated
                $updateData['charge_amount'] = $calculatedPrice;

                // Log price confirmation event
                $sourceItem = $transfer->transferItems->first()->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_price_confirmed',
                        $request->user(),
                        null,
                        "Transfer price confirmed at \${$calculatedPrice} (Transfer #{$transfer->id})",
                        [
                            'transfer_id' => $transfer->id,
                            'confirmed_price' => $calculatedPrice,
                        ]
                    );
                }
            }

            $transfer->update($updateData);
            $transfer->refresh(); // Refresh to get updated values

            // Check if both parties have now approved AND no price override approval is pending
            $canProceedToApproved = $transfer->receiver_approved_at && !$transfer->awaiting_price_override_approval;

            if ($canProceedToApproved) {
                // Calculate total quantity from all items
                $totalQuantity = $transfer->transferItems->sum('quantity');
                $transfer->update([
                    'quantity_approved' => $totalQuantity,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items with approved quantity
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity_approved' => $transferItem->quantity]);
                }

                // Both trusted and ad-hoc transfers move to "approved" status
                $transfer->update(['status' => 'approved']);
                $transfer->refresh();

                // Apply trust charge now that transfer is approved
                $this->applyTrustChargeOnApproval($transfer, $request->user());

                // Adjust inventory now that transfer is approved (for permanent transfers)
                $this->adjustInventoryOnApproval($transfer, $request->user());

                // IMPORTANT: Refresh transfer to ensure trust_relationship_transaction_id is loaded
                // This prevents double-charging in autoCompleteWithConfiguration
                $transfer->refresh();

                // Send approval notification to source location managers
                // Only send when both parties have approved (transfer is fully approved)
                $this->sendTransferApprovedNotification($transfer);

                // If receipt is pre-configured, auto-complete the transfer
                if ($transfer->hasReceiptConfiguration()) {
                    $this->autoCompleteWithConfiguration($transfer, $request->user());
                    $transfer->refresh();
                }
            } else {
                // Only one party has approved - notify the other party that still needs to approve
                // Do NOT send this if both parties have approved (handled above)
                if (!$transfer->receiver_approved_at && $transfer->destination_location_id) {
                    $this->sendApprovalNotification($transfer, 'receiver');
                }
            }

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_sender_approved',
                $request->user(),
                null,
                "Sender approved transfer from {$location->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer fully approved and completed! Items have been transferred.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer fully approved! The receiver can now complete the transfer to receive the items.';
            } elseif ($transfer->awaiting_price_override_approval) {
                $message = 'Sender approval recorded. The receiver must approve the price change before the transfer can proceed.';
            } else {
                $message = 'Sender approval recorded. Waiting for receiver approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer (sender)', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }

    /**
     * Receiver approves their side of a transfer (dual approval workflow).
     * Used for both ad-hoc and trusted transfers that require dual approval.
     */
    public function receiverApprove(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can provide receiver approval.']);
        }

        if ($transfer->receiver_approved_at) {
            return back()->withErrors(['error' => 'Receiver has already approved this transfer.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        // For ad-hoc transfers, ensure the other party has joined before allowing approval
        if (!$transfer->is_trusted_transfer && !$transfer->source_location_id) {
            return back()->withErrors(['error' => 'Cannot approve transfer until the sender has joined via the pairing link.']);
        }

        // Validate receipt configuration if provided
        $rules = [
            'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
            'merge_with_item_id' => 'nullable|exists:items,id',
            'new_item_name' => 'nullable|string|max:255',
            'new_item_sku' => 'nullable|string|max:255',
            'new_item_price' => 'nullable|numeric|min:0',
            'new_item_notes' => 'nullable|string',
        ];

        $validated = $request->validate($rules);

        DB::beginTransaction();
        try {
            // Prepare receipt configuration data if provided
            $receiptConfig = [];
            if (isset($validated['completion_option'])) {
                $receiptConfig = [
                    'completion_option' => $validated['completion_option'],
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'new_item_name' => $validated['new_item_name'] ?? null,
                    'new_item_sku' => $validated['new_item_sku'] ?? null,
                    'new_item_price' => $validated['new_item_price'] ?? null,
                    'new_item_notes' => $validated['new_item_notes'] ?? null,
                    'receipt_configured_at' => now(),
                    'receipt_configured_by_user_id' => $request->user()->id,
                ];
            }

            $transfer->update(array_merge([
                'receiver_approved_at' => now(),
                'receiver_approved_by_user_id' => $request->user()->id,
            ], $receiptConfig));

            // Check if both parties have now approved
            if ($transfer->sender_approved_at) {
                // Calculate total quantity from all items
                $totalQuantity = $transfer->transferItems->sum('quantity');
                $transfer->update([
                    'quantity_approved' => $totalQuantity,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items with approved quantity
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity_approved' => $transferItem->quantity]);
                }

                // Both trusted and ad-hoc transfers move to "approved" status
                $transfer->update(['status' => 'approved']);
                $transfer->refresh();

                // Apply trust charge now that transfer is approved
                $this->applyTrustChargeOnApproval($transfer, $request->user());

                // Adjust inventory now that transfer is approved (for permanent transfers)
                $this->adjustInventoryOnApproval($transfer, $request->user());

                // Send approval notification to source location managers
                // Only send when both parties have approved (transfer is fully approved)
                $this->sendTransferApprovedNotification($transfer);

                // If receipt is pre-configured, auto-complete the transfer
                if ($transfer->hasReceiptConfiguration()) {
                    $this->autoCompleteWithConfiguration($transfer, $request->user());
                    $transfer->refresh();
                }
            } else {
                // Only one party has approved - notify the other party that still needs to approve
                // Do NOT send this if both parties have approved (handled above)
                if (!$transfer->sender_approved_at && $transfer->source_location_id) {
                    $this->sendApprovalNotification($transfer, 'sender');
                }
            }

            // Log history for all items
            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_receiver_approved',
                        $request->user(),
                        null,
                        "Receiver approved transfer at {$location->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id, 'transfer_item_id' => $transferItem->id]
                    );
                }
            }

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer fully approved and completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer fully approved! You can now complete the transfer to receive the items.';
            } else {
                $message = 'Receiver approval recorded. Waiting for sender approval.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve transfer (receiver)', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve transfer. Please try again.']);
        }
    }

    /**
     * Receiver approves a price override on a receiver-initiated transfer.
     * Required when sender overrides the price on a transfer the receiver initiated.
     */
    public function approvePriceOverride(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can approve price overrides.']);
        }

        if (!$transfer->awaiting_price_override_approval) {
            return back()->withErrors(['error' => 'This transfer does not require price override approval.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        DB::beginTransaction();
        try {
            // Set the effective charge amount to the override amount
            // Also approve the transfer on the receiver's behalf (approving price = approving transfer)
            $updateData = [
                'price_override_approved' => true,
                'price_override_approved_by_user_id' => $request->user()->id,
                'price_override_approved_at' => now(),
                'awaiting_price_override_approval' => false,
                'charge_amount' => $transfer->override_charge_amount,
            ];

            // If receiver hasn't approved the transfer yet, do so now
            if (!$transfer->receiver_approved_at) {
                $updateData['receiver_approved_at'] = now();
                $updateData['receiver_approved_by_user_id'] = $request->user()->id;
            }

            $transfer->update($updateData);

            // Log the approval
            $sourceItem = $transfer->transferItems->first()?->sourceItem;
            if ($sourceItem) {
                ItemHistory::log(
                    $sourceItem,
                    'transfer_price_override_approved',
                    $request->user(),
                    null,
                    "Receiver approved price override of \${$transfer->override_charge_amount} (Transfer #{$transfer->id})",
                    [
                        'transfer_id' => $transfer->id,
                        'calculated_price' => $transfer->calculated_charge_amount,
                        'override_price' => $transfer->override_charge_amount,
                    ]
                );
            }

            // Refresh to get updated values
            $transfer->refresh();

            // Now check if both parties have approved and proceed
            if ($transfer->sender_approved_at && $transfer->receiver_approved_at) {
                // Calculate total quantity from all items
                $totalQuantity = $transfer->transferItems->sum('quantity');
                $transfer->update([
                    'quantity_approved' => $totalQuantity,
                    'approved_by_user_id' => $request->user()->id,
                ]);

                // Update transfer items with approved quantity
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update(['quantity_approved' => $transferItem->quantity]);
                }

                // Move to "approved" status
                $transfer->update(['status' => 'approved']);
                $transfer->refresh();

                // Apply trust charge now that transfer is approved
                $this->applyTrustChargeOnApproval($transfer, $request->user());

                // Adjust inventory now that transfer is approved (for permanent transfers)
                $this->adjustInventoryOnApproval($transfer, $request->user());

                // Send approval notification to source location managers
                $this->sendTransferApprovedNotification($transfer);

                // If receipt is pre-configured, auto-complete the transfer
                if ($transfer->hasReceiptConfiguration()) {
                    $this->autoCompleteWithConfiguration($transfer, $request->user());
                    $transfer->refresh();
                }
            }

            DB::commit();

            // Determine success message
            if ($transfer->status === 'completed') {
                $message = 'Price override approved and transfer completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Price override approved! The transfer is now fully approved and ready to complete.';
            } else {
                $message = 'Price override approved. Waiting for remaining approvals.';
            }

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to approve price override', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to approve price override. Please try again.']);
        }
    }

    /**
     * Receiver rejects a price override on a receiver-initiated transfer.
     * This immediately cancels the transfer.
     */
    public function rejectPriceOverride(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        if ($transfer->destination_location_id !== $location->id) {
            return back()->withErrors(['error' => 'Only the destination location can reject price overrides.']);
        }

        if (!$transfer->awaiting_price_override_approval) {
            return back()->withErrors(['error' => 'This transfer does not require price override approval.']);
        }

        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        DB::beginTransaction();
        try {
            // Record the rejection
            $transfer->update([
                'price_override_approved' => false,
                'price_override_approved_by_user_id' => $request->user()->id,
                'price_override_approved_at' => now(),
                'awaiting_price_override_approval' => false,
                'status' => 'cancelled',
            ]);

            // Log the rejection
            $sourceItem = $transfer->transferItems->first()?->sourceItem;
            if ($sourceItem) {
                ItemHistory::log(
                    $sourceItem,
                    'transfer_price_override_rejected',
                    $request->user(),
                    null,
                    "Receiver rejected price override of \${$transfer->override_charge_amount}. Transfer cancelled. (Transfer #{$transfer->id})",
                    [
                        'transfer_id' => $transfer->id,
                        'calculated_price' => $transfer->calculated_charge_amount,
                        'override_price' => $transfer->override_charge_amount,
                    ]
                );
            }

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Price override rejected. Transfer has been cancelled.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to reject price override', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to reject price override. Please try again.']);
        }
    }

    /**
     * Reject a transfer.
     */
    public function reject(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Source location can reject, or global admin can reject from either side
        $isSource = $transfer->source_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        if (!$isSource && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the source location can reject transfers.']);
        }

        // Verify transfer is pending
        if ($transfer->status !== 'pending') {
            return back()->withErrors(['error' => 'Transfer is not pending.']);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $transfer->update([
                'status' => 'rejected',
                'notes' => $validated['notes'] ?? $transfer->notes,
            ]);

            // Log history
            $sourceItem = $transfer->transferItems->first()->sourceItem;
            ItemHistory::log(
                $sourceItem,
                'transfer_rejected',
                $request->user(),
                null,
                "Transfer rejected by {$location->name} (Transfer #{$transfer->id})",
                ['transfer_id' => $transfer->id]
            );

            // Send rejection notification to source location managers
            $this->sendTransferRejectedNotification($transfer);

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer rejected.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to reject transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to reject transfer. Please try again.']);
        }
    }

    /**
     * Cancel a transfer.
     */
    public function cancel(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        $isGlobalAdmin = $request->user()->isAdmin();

        // Source can cancel approved transfers, destination can cancel pending requests, admin can cancel any
        $canCancel = false;
        if ($isGlobalAdmin) {
            $canCancel = true;
        } elseif ($isSource && $transfer->status === 'approved') {
            $canCancel = true;
        } elseif ($isDestination && $transfer->status === 'pending') {
            $canCancel = true;
        }

        if (!$canCancel) {
            return back()->withErrors(['error' => 'You cannot cancel this transfer.']);
        }

        // Verify transfer is pending or approved
        if (!in_array($transfer->status, ['pending', 'approved'])) {
            return back()->withErrors(['error' => 'Transfer cannot be cancelled.']);
        }

        DB::beginTransaction();
        try {
            $transfer->update(['status' => 'cancelled']);

            // Log history (if source item exists - may be null for receiver-initiated transfers)
            $firstTransferItem = $transfer->transferItems->first();
            if ($firstTransferItem && $firstTransferItem->sourceItem) {
                ItemHistory::log(
                    $firstTransferItem->sourceItem,
                    'transfer_cancelled',
                    $request->user(),
                    null,
                    "Transfer cancelled by {$location->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id]
                );
            }

            DB::commit();

            return redirect()->route('locations.transfers.index', $location)
                ->with('success', 'Transfer cancelled.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to cancel transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to cancel transfer. Please try again.']);
        }
    }

    /**
     * Get suggested item matches for a source item at the destination location.
     * Used when pre-configuring receipt options during transfer creation.
     */
    public function getSuggestedMatches(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'source_item_id' => 'required|exists:items,id',
        ]);

        $sourceItem = Item::findOrFail($validated['source_item_id']);

        // Find potential matches with confidence scoring
        $matchedItems = Item::findMatchesFor($sourceItem, $location->id);

        $suggestedMatch = null;
        $destinationItems = [];

        // Get the best match (highest confidence)
        if ($matchedItems->isNotEmpty()) {
            $bestMatch = $matchedItems->first();
            // Only suggest if confidence is >= 50
            if ($bestMatch->confidence >= 50) {
                $suggestedMatch = [
                    'id' => $bestMatch->id,
                    'name' => $bestMatch->name,
                    'sku' => $bestMatch->sku,
                    'quantity_on_hand' => $bestMatch->quantity_on_hand,
                    'confidence' => $bestMatch->confidence,
                    'price' => $bestMatch->price,
                ];
            }
        }

        // Get all destination items for manual selection (with vendor item numbers for search)
        $destinationItems = $this->getDestinationItemsWithVendors($location->id);

        return response()->json([
            'suggestedMatch' => $suggestedMatch,
            'destinationItems' => $destinationItems,
            'sourceItem' => [
                'id' => $sourceItem->id,
                'name' => $sourceItem->name,
                'sku' => $sourceItem->sku,
                'price' => $sourceItem->price,
                'notes' => $sourceItem->notes,
            ],
        ]);
    }

    /**
     * Complete a transfer (receive items at destination).
     * Also allows receiver to configure merge settings while transfer is still pending (after receiver approval).
     */
    public function complete(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        $isGlobalAdmin = $request->user()->isAdmin();
        $isDestination = $transfer->destination_location_id === $location->id;

        // Only destination can complete, unless global admin
        if (!$isDestination && !$isGlobalAdmin) {
            return back()->withErrors(['error' => 'Only the destination location can complete transfers.']);
        }

        // Scenarios for configuring receipt settings:
        // 1. Transfer is approved (both parties approved) - complete the transfer
        // 2. Transfer is pending but receiver has approved - save merge settings for later completion
        // 3. For SENDER-INITIATED transfers: receiver can configure before approving (parallel workflow)
        //    - Sender-initiated: source_location_id is set initially, destination_location_id is null (awaiting receiver)
        //    - In this case, receiver can configure as soon as source item exists
        // 4. For RECEIVER-INITIATED transfers: receiver can only configure AFTER sender approves (sequential workflow)
        //    - Receiver-initiated: destination_location_id is set initially, source_location_id is null (awaiting sender)
        //    - In this case, receiver must wait for sender_approved_at before configuring

        $receiverHasApproved = $transfer->receiver_approved_at !== null;
        $sourceItem = $transfer->transferItems->first()?->sourceItem;
        $isPendingWithReceiverApproval = $transfer->status === 'pending' && $receiverHasApproved;
        $isApprovedAndReadyToComplete = $transfer->status === 'approved';

        // Determine if this is sender-initiated or receiver-initiated
        $transfer->load('requestedBy.locations');
        $isSenderInitiated = false;
        if ($transfer->requestedBy && $transfer->requestedBy->locations) {
            if ($transfer->source_location_id) {
                $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
            } elseif ($transfer->destination_location_id) {
                // If source is null but destination is set, it's receiver-initiated
                $isSenderInitiated = false;
            }
        }

        // For sender-initiated: allow configuration as soon as source item exists (parallel workflow)
        // For receiver-initiated: only allow configuration after sender approves (sequential workflow)
        $isPendingWithSourceItem = $transfer->status === 'pending' && $sourceItem && (
            ($isSenderInitiated) ||
            (!$isSenderInitiated && $transfer->sender_approved_at)
        );

        if (!$isApprovedAndReadyToComplete && !$isPendingWithReceiverApproval && !$isPendingWithSourceItem) {
            if (!$isSenderInitiated && !$transfer->sender_approved_at && $sourceItem) {
                return back()->withErrors(['error' => 'You must wait for the sender to approve before configuring receipt settings.']);
            }
            return back()->withErrors(['error' => 'Transfer must have a source item before you can configure receipt settings.']);
        }

        // Log the incoming request data for debugging
        \Log::info('Transfer completion request', [
            'transfer_id' => $transfer->id,
            'request_data' => $request->all(),
        ]);

        // Check if this is a multi-item request (items array) or legacy single-item request
        $isMultiItem = $request->has('items') && is_array($request->input('items'));

        if ($isMultiItem) {
            // Multi-item validation
            $rules = [
                'items' => 'required|array|min:1',
                'items.*.transfer_item_id' => 'required|exists:transfer_items,id',
                'items.*.completion_option' => 'required|in:merge_suggested,merge_manual,create_new',
                'items.*.merge_with_item_id' => 'nullable|exists:items,id',
                'items.*.new_item_name' => 'nullable|string|max:255',
                'items.*.new_item_sku' => 'nullable|string|max:255',
                'items.*.new_item_price' => 'nullable|numeric|min:0',
                'items.*.new_item_notes' => 'nullable|string',
            ];

            $validated = $request->validate($rules);

            // Validate each item's configuration
            foreach ($validated['items'] as $index => $itemConfig) {
                $option = $itemConfig['completion_option'];
                if (in_array($option, ['merge_suggested', 'merge_manual']) && empty($itemConfig['merge_with_item_id'])) {
                    return back()->withErrors(["items.{$index}.merge_with_item_id" => 'You must select an item to merge with.']);
                }
                if ($option === 'create_new' && empty($itemConfig['new_item_name'])) {
                    return back()->withErrors(["items.{$index}.new_item_name" => 'You must provide a name for the new item.']);
                }
            }
        } else {
            // Legacy single-item validation
            // For backward compatibility: infer completion_option from create_new_item if not provided
            $hasCompletionOption = $request->has('completion_option');
            $createNewItem = $request->input('create_new_item') === true || $request->input('create_new_item') === '1' || $request->input('create_new_item') === 1;
            $hasMergeItem = $request->filled('merge_with_item_id');

            // Infer completion_option for backward compatibility
            if (!$hasCompletionOption) {
                if ($createNewItem) {
                    $request->merge(['completion_option' => 'create_new']);
                } elseif ($hasMergeItem) {
                    $request->merge(['completion_option' => 'merge_manual']);
                }
            }

            $rules = [
                'completion_option' => 'required|in:merge_suggested,merge_manual,create_new',
                'merge_with_item_id' => [
                    'nullable',
                    'exists:items,id',
                    function ($attribute, $value, $fail) use ($request) {
                        $option = $request->input('completion_option');
                        if (in_array($option, ['merge_suggested', 'merge_manual']) && !$value) {
                            $fail('You must select an item to merge with.');
                        }
                    },
                ],
                'create_new_item' => 'nullable|boolean',
            ];

            // Only validate new item fields if creating a new item
            if ($createNewItem) {
                $rules['new_item_name'] = 'nullable|string|max:255';
                $rules['new_item_sku'] = 'nullable|string|max:255';
                $rules['new_item_price'] = 'nullable|numeric|min:0';
                $rules['new_item_notes'] = 'nullable|string';
            }

            $validated = $request->validate($rules);

            // Convert legacy format to items array for unified processing
            $firstTransferItem = $transfer->transferItems->first();
            if ($firstTransferItem) {
                $validated['items'] = [[
                    'transfer_item_id' => $firstTransferItem->id,
                    'completion_option' => $validated['completion_option'],
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'new_item_name' => $validated['new_item_name'] ?? null,
                    'new_item_sku' => $validated['new_item_sku'] ?? null,
                    'new_item_price' => $validated['new_item_price'] ?? null,
                    'new_item_notes' => $validated['new_item_notes'] ?? null,
                ]];
            }
        }

        // If transfer is still pending (not yet approved by both parties), save the merge settings
        // For receiver-initiated ad-hoc transfers where sender has approved, also auto-approve as receiver
        if ($isPendingWithReceiverApproval || $isPendingWithSourceItem) {
            DB::beginTransaction();
            try {
                // Save per-item receipt configuration
                foreach ($validated['items'] as $itemConfig) {
                    $transferItem = TransferItem::find($itemConfig['transfer_item_id']);
                    if ($transferItem && $transferItem->transfer_id === $transfer->id) {
                        $transferItem->update([
                            'completion_option' => $itemConfig['completion_option'],
                            'merge_with_item_id' => $itemConfig['merge_with_item_id'] ?? null,
                            'new_item_name' => $itemConfig['new_item_name'] ?? null,
                            'new_item_sku' => $itemConfig['new_item_sku'] ?? null,
                            'new_item_price' => $itemConfig['new_item_price'] ?? null,
                            'new_item_notes' => $itemConfig['new_item_notes'] ?? null,
                            'receipt_configured_at' => now(),
                        ]);
                    }
                }

                // Update transfer-level receipt configuration timestamp
                $transferUpdateData = [
                    'receipt_configured_at' => now(),
                    'receipt_configured_by_user_id' => $request->user()->id,
                ];

                // For receiver-initiated ad-hoc transfers: if sender has approved and receiver hasn't,
                // auto-approve as receiver when saving receipt settings (combine config + approve into one step)
                $shouldAutoApproveAsReceiver = !$transfer->is_trusted_transfer &&
                    !$isSenderInitiated &&
                    $transfer->sender_approved_at &&
                    !$transfer->receiver_approved_at;

                if ($shouldAutoApproveAsReceiver) {
                    $transferUpdateData['receiver_approved_at'] = now();
                    $transferUpdateData['receiver_approved_by_user_id'] = $request->user()->id;
                }

                $transfer->update($transferUpdateData);

                // Check if transfer is now fully approved (both parties approved)
                $transfer->refresh();
                $nowFullyApproved = $transfer->sender_approved_at && $transfer->receiver_approved_at;

                if ($nowFullyApproved) {
                    // Update status to approved and set quantity_approved so the completion logic can run
                    $totalQuantity = $transfer->transferItems->sum('quantity');
                    $transfer->update([
                        'status' => 'approved',
                        'quantity_approved' => $totalQuantity,
                        'approved_by_user_id' => $request->user()->id,
                    ]);

                    // Update transfer items with approved quantity
                    foreach ($transfer->transferItems as $transferItem) {
                        $transferItem->update([
                            'quantity_approved' => $transferItem->quantity,
                        ]);
                    }

                    // Refresh to get updated status
                    $transfer->refresh();

                    // Note: Trust charge is NOT applied here because it should have already been
                    // applied in the approval method (senderApprove/receiverApprove) when the
                    // final approval was given. Receipt configuration is a separate action.

                    DB::commit();

                    // Proceed to complete the transfer immediately
                    // (fall through to the completion logic below by not returning here)
                } else {
                    DB::commit();

                    // Different success messages based on approval status
                    $itemCount = count($validated['items']);
                    $itemText = $itemCount > 1 ? "for {$itemCount} items" : '';
                    if ($receiverHasApproved) {
                        $message = "Receipt settings saved{$itemText}. Transfer will be completed automatically when the sender approves.";
                    } else {
                        $message = "Receipt settings saved{$itemText}. You can now approve the transfer when ready.";
                    }

                    return redirect()->route('locations.transfers.show', [$location, $transfer])
                        ->with('success', $message);
                }
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::error('Failed to save receipt settings', ['exception' => $e, 'transfer_id' => $transfer->id]);
                return back()->withErrors(['error' => 'Failed to save receipt settings. Please try again.']);
            }
        }

        // Transfer is approved - proceed with actual completion
        // Always use destination location for item creation, not the viewing location
        $destinationLocation = $transfer->destinationLocation;

        DB::beginTransaction();
        try {
            $totalTransferValue = 0;
            $itemsProcessed = 0;

            // Build a map of transfer_item_id to config from validated items
            $itemConfigMap = collect($validated['items'])->keyBy('transfer_item_id');

            // Process each transfer item
            foreach ($transfer->transferItems as $transferItem) {
                $sourceItem = $transferItem->sourceItem;
                if (!$sourceItem) {
                    continue; // Skip items without source (shouldn't happen for approved transfers)
                }

                // Get config for this item - from request or from stored per-item config
                $itemConfig = $itemConfigMap->get($transferItem->id);
                $completionOption = $itemConfig['completion_option'] ?? $transferItem->completion_option;
                $mergeWithItemId = $itemConfig['merge_with_item_id'] ?? $transferItem->merge_with_item_id;
                $newItemName = $itemConfig['new_item_name'] ?? $transferItem->new_item_name;
                $newItemSku = $itemConfig['new_item_sku'] ?? $transferItem->new_item_sku;
                $newItemPrice = $itemConfig['new_item_price'] ?? $transferItem->new_item_price;
                $newItemNotes = $itemConfig['new_item_notes'] ?? $transferItem->new_item_notes;

                $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
                $isLoan = $transferItem->isLoan();

                // For permanent transfers, quantity was already reduced from source item at approval stage
                // (when transfer went through normal approval workflow).
                // However, if transfer was created directly as approved (e.g., in tests), the approval
                // timestamps won't be set, so we need to adjust inventory here as a fallback.
                // For loans, we do NOT reduce quantity_on_hand - the item stays at source
                // but will be tracked as "checked out" via ItemCheckout (created below if needed).
                $needsInventoryAdjustment = !$isLoan &&
                    (!$transfer->sender_approved_at && !$transfer->receiver_approved_at);

                if ($needsInventoryAdjustment) {
                    $sourceItem->adjustQuantity(-$quantityApproved, 'Transferred to ' . $destinationLocation->name);
                    $sourceItem->checkAndNotifyLowStock();
                }

                $isCreateNew = $completionOption === 'create_new';
                $destinationItem = null;

                if ($isCreateNew) {
                    // Create new item at destination using provided or source item data
                    $destinationItem = $destinationLocation->items()->create([
                        'name' => $newItemName ?? $sourceItem->name,
                        'sku' => $newItemSku ?? $sourceItem->sku,
                        'price' => $newItemPrice ?? $sourceItem->price,
                        'quantity_on_hand' => $quantityApproved,
                        'restock_threshold' => null, // Location-specific - destination should set their own threshold
                        'consumable' => $sourceItem->consumable,
                        'notes' => $newItemNotes ?? $sourceItem->notes,
                        'storage_location' => $sourceItem->storage_location,
                        'custom_field_values' => $sourceItem->custom_field_values,
                    ]);

                    // Copy categories
                    $destinationItem->categories()->attach($sourceItem->categories->pluck('id'));

                    // Copy vendor associations with their pivot data
                    foreach ($sourceItem->vendors as $vendor) {
                        $destinationItem->vendors()->attach($vendor->id, [
                            'item_number' => $vendor->pivot->item_number,
                            'product_link' => $vendor->pivot->product_link,
                        ]);
                    }

                    // Update transfer item with item names for traceability
                    $transferItem->update([
                        'destination_item_id' => $destinationItem->id,
                        'merged' => false,
                        'source_item_name' => $sourceItem->name,
                        'destination_item_name' => null, // New item, name is in the item record
                    ]);

                    // Log history for new item
                    ItemHistory::log(
                        $destinationItem,
                        'created',
                        $request->user(),
                        $quantityApproved,
                        "Created from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                    );
                } elseif ($mergeWithItemId) {
                    // Merge with existing item
                    $destinationItem = Item::findOrFail($mergeWithItemId);

                    // Verify item belongs to destination location
                    if ($destinationItem->location_id !== $destinationLocation->id) {
                        throw new \Exception("Target item '{$destinationItem->name}' does not belong to the destination location.");
                    }

                    // Merge quantities
                    $destinationItem->adjustQuantity($quantityApproved, 'Merged from transfer');

                    // Update transfer item with item names for traceability
                    $transferItem->update([
                        'destination_item_id' => $destinationItem->id,
                        'merged' => true,
                        'source_item_name' => $sourceItem->name,
                        'destination_item_name' => $destinationItem->name,
                    ]);

                    // Log history for merged item
                    ItemHistory::log(
                        $destinationItem,
                        'merged',
                        $request->user(),
                        $quantityApproved,
                        "Merged from transfer from {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id, 'source_item_id' => $sourceItem->id]
                    );
                }

                // For loan transfers, create ItemCheckout records at both source and destination
                if ($isLoan) {
                    // Source checkout: track items loaned to destination
                    $sourceCheckout = $sourceItem->checkouts()->create([
                        'user_id' => $request->user()->id,
                        'borrowing_location_id' => $destinationLocation->id,
                        'transfer_item_id' => $transferItem->id,
                        'quantity' => $quantityApproved,
                        'checked_out_at' => now(),
                        'expected_return_at' => $transferItem->expected_return_at,
                        'notes' => "Loan transfer #{$transfer->id} to {$destinationLocation->name}",
                    ]);

                    // Log history for the source checkout
                    ItemHistory::log(
                        $sourceItem,
                        'checkout',
                        $request->user(),
                        -$quantityApproved,
                        "Loan to {$destinationLocation->name} (Transfer #{$transfer->id})",
                        ['checkout_id' => $sourceCheckout->id, 'transfer_id' => $transfer->id]
                    );

                    // Destination checkout: indicate items need to be returned to source
                    // This is a tracking-only checkout - it doesn't reduce available quantity
                    if ($destinationItem) {
                        $destCheckout = $destinationItem->checkouts()->create([
                            'user_id' => $request->user()->id,
                            'borrowing_location_id' => $transfer->source_location_id, // Source is the "lender"
                            'transfer_item_id' => $transferItem->id,
                            'quantity' => $quantityApproved,
                            'checked_out_at' => now(),
                            'expected_return_at' => $transferItem->expected_return_at,
                            'notes' => "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - needs to be returned",
                            'is_tracking_only' => true, // Tracking only - borrowed items remain fully available
                        ]);

                        // Log history for the destination checkout (no quantity change since it's tracking-only)
                        ItemHistory::log(
                            $destinationItem,
                            'checkout',
                            $request->user(),
                            0, // No quantity change - tracking only
                            "Borrowed from {$transfer->sourceLocation->name} (Transfer #{$transfer->id}) - tracking only",
                            ['checkout_id' => $destCheckout->id, 'transfer_id' => $transfer->id, 'is_tracking_only' => true]
                        );
                    }
                }

                // Log history for source item
                // Only log quantity change if inventory was actually adjusted at completion
                // (i.e., if it wasn't already adjusted at approval stage)
                $quantityChange = $needsInventoryAdjustment ? -$quantityApproved : 0;
                ItemHistory::log(
                    $sourceItem,
                    'transferred',
                    $request->user(),
                    $quantityChange,
                    "Transferred to {$destinationLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id]
                );

                // Calculate the transfer value for this item (item price × quantity)
                $itemValue = ($sourceItem->price ?? 0) * $quantityApproved;
                $totalTransferValue += $itemValue;
                $itemsProcessed++;
            }

            // Update transfer status
            $transfer->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            // Handle balance updates for total transfer value
            // Skip if charge was already applied at approval time
            if (!$transfer->trust_relationship_transaction_id) {
                // Use the confirmed/overridden charge_amount if set, otherwise fall back to calculated value
                $effectiveChargeAmount = $transfer->charge_amount ?? $transfer->getEffectiveChargeAmount();

                if ($effectiveChargeAmount > 0 || $totalTransferValue > 0) {
                    // Update trust relationship balance
                    $trustRelationship = \App\Models\TrustRelationship::where(function ($query) use ($transfer) {
                        $query->where('requester_location_id', $transfer->source_location_id)
                            ->where('requested_location_id', $transfer->destination_location_id);
                    })
                        ->orWhere(function ($query) use ($transfer) {
                            $query->where('requester_location_id', $transfer->destination_location_id)
                                ->where('requested_location_id', $transfer->source_location_id);
                        })
                        ->where('status', 'approved')
                        ->whereNull('revoked_at')
                        ->first();

                    if ($trustRelationship) {
                    // Check charge setting for the sender (source location)
                    $chargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);

                    // Determine if we should apply charge
                    $shouldCharge = false;
                    if ($chargeSetting === 'always') {
                        $shouldCharge = true;
                    } elseif ($chargeSetting === 'ask') {
                        // Check if charge_applied was explicitly set during sender approval
                        $shouldCharge = $transfer->charge_applied ?? false;
                    }
                    // If 'never', shouldCharge remains false

                    // Use the effective charge amount (overridden or calculated from pricing workflow)
                    // Only fall back to item-calculated totalTransferValue if no pricing workflow was used
                    $chargeAmount = $effectiveChargeAmount > 0 ? $effectiveChargeAmount : $totalTransferValue;

                    if ($shouldCharge && $chargeAmount > 0) {
                        $itemText = $itemsProcessed > 1 ? "{$itemsProcessed} items" : "1 item";

                        try {
                            // Source location credits the relationship (destination owes them)
                            $transaction = $trustRelationship->credit(
                                $chargeAmount,
                                $request->user(),
                                $transfer->sourceLocation,
                                "Transfer #{$transfer->id}: {$itemText} to {$destinationLocation->name}",
                                $transfer
                            );

                            // Link the transfer to the transaction
                            // Only update charge_amount if not already set by pricing workflow
                            $updateData = [
                                'trust_relationship_transaction_id' => $transaction->id,
                                'charge_applied' => true,
                            ];
                            if (!$transfer->charge_amount) {
                                $updateData['charge_amount'] = $chargeAmount;
                            }
                            $transfer->update($updateData);
                        } catch (\Exception $e) {
                            // Log error but don't fail the transfer
                            \Log::error("Failed to apply trust charge for transfer #{$transfer->id}: " . $e->getMessage());
                        }
                    }
                }
                }
            }

            DB::commit();

            $itemText = $itemsProcessed > 1 ? "{$itemsProcessed} items" : "1 item";
            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', "Transfer completed successfully. {$itemText} transferred.");
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to complete transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to complete transfer. Please try again.']);
        }
    }

    /**
     * Return a loaned item.
     */
    public function returnLoan(Request $request, Location $location, Transfer $transfer)
    {
        Gate::authorize('manageInventory', $location);

        // Verify this transfer has loan items
        if (!$transfer->hasLoanItems()) {
            return back()->withErrors(['error' => 'This is not a loan transfer.']);
        }

        // Verify transfer is completed
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'Transfer must be completed before return.']);
        }

        // Verify not already returned
        if ($transfer->actual_return_at) {
            return back()->withErrors(['error' => 'Loan has already been returned.']);
        }

        DB::beginTransaction();
        try {
            $transferItem = $transfer->transferItems->first();
            $sourceItem = $transferItem->sourceItem;
            $destinationItem = $transferItem->destinationItem;
            $quantity = $transfer->quantity_approved;

            // With the new loan behavior:
            // - Source quantity was NOT reduced when loaned (items tracked via checkout)
            // - Destination quantity WAS added (they had physical possession)
            // On return:
            // - Source: No quantity adjustment needed (checkout will be marked returned)
            // - Destination: Reduce quantity (they no longer have the items)

            // Remove from destination (they're returning the physical items)
            if ($destinationItem) {
                $destinationItem->adjustQuantity(-$quantity, 'Loan returned to ' . $transfer->sourceLocation->name);
            }

            // Update transfer
            $transfer->update(['actual_return_at' => now()]);

            // Mark all checkouts associated with this transfer item as returned
            // There should be checkouts on both source and destination items
            $checkouts = \App\Models\ItemCheckout::where('transfer_item_id', $transferItem->id)
                ->whereNull('returned_at')
                ->get();

            foreach ($checkouts as $checkout) {
                $checkout->markAsReturned();

                // Log checkout return history for the item
                $item = $checkout->item;
                if ($item) {
                    ItemHistory::log(
                        $item,
                        'checkin',
                        $request->user(),
                        $quantity,
                        "Loan returned (Transfer #{$transfer->id})",
                        ['checkout_id' => $checkout->id, 'transfer_id' => $transfer->id]
                    );
                }
            }

            // Log history for source item
            ItemHistory::log(
                $sourceItem,
                'loan_returned',
                $request->user(),
                $quantity,
                "Loan returned from {$transfer->destinationLocation->name}",
                ['transfer_id' => $transfer->id]
            );

            DB::commit();

            return redirect()->route('locations.transfers.show', [$location, $transfer])
                ->with('success', 'Loan returned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to return loan', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to return loan. Please try again.']);
        }
    }

    /**
     * Show the pairing code entry form.
     */
    public function showJoinForm(Location $location): Response
    {
        Gate::authorize('manageInventory', $location);

        // Get items from this location (for when joining as sender)
        $items = $location->items()->orderBy('name')->get(['id', 'name', 'sku', 'quantity_on_hand']);

        // Get token from session flash (for auto-redirect from join link)
        $token = session('token');

        return Inertia::render('Locations/Transfers/Join', [
            'location' => $location,
            'items' => $items,
            'token' => $token, // Pass token to Vue component for auto-lookup
        ]);
    }

    /**
     * Lookup a transfer by join token or pairing code (for AJAX validation).
     */
    public function lookupPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'token' => 'nullable|string|min:6',
            'pairing_code' => 'nullable|string|size:6',
        ]);

        // Use token if provided, otherwise fall back to pairing_code
        $token = $validated['token'] ?? strtoupper($validated['pairing_code'] ?? '');

        if (!$token) {
            return response()->json(['error' => 'Please provide a join code.'], 400);
        }

        $transfer = Transfer::byJoinToken($token)
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem'])
            ->first();

        if (!$transfer) {
            return response()->json(['error' => 'Invalid or expired join link.'], 404);
        }

        // Get all locations the user can access (for multi-location selection)
        // For global admins, they can access ALL locations
        // For regular users, only get locations they're members of
        $user = $request->user();
        if ($user->isAdmin()) {
            $allUserLocations = \App\Models\Location::orderBy('name')
                ->select(['id', 'name'])
                ->get();
        } else {
            $allUserLocations = $user->locations()
                ->select(['locations.id', 'locations.name'])
                ->get();
        }

        $userLocations = $allUserLocations
            ->map(function ($loc) use ($transfer) {
                // Determine the role each location would play
                $needsSource = $transfer->source_location_id === null;
                $needsDestination = $transfer->destination_location_id === null;
                $isExistingSource = $transfer->source_location_id === $loc->id;
                $isExistingDestination = $transfer->destination_location_id === $loc->id;

                // Determine if this location can join
                $canJoin = $needsSource || $needsDestination || $isExistingSource || $isExistingDestination;

                // Determine the role this location would have
                $role = null;
                if ($isExistingSource) {
                    $role = 'existing_source';
                } elseif ($isExistingDestination) {
                    $role = 'existing_destination';
                } elseif ($needsSource) {
                    $role = 'new_source';
                } elseif ($needsDestination) {
                    $role = 'new_destination';
                }

                return [
                    'id' => $loc->id,
                    'name' => $loc->name,
                    'can_join' => $canJoin,
                    'role' => $role,
                ];
            })
            ->filter(fn ($loc) => $loc['can_join']); // Only return locations that can join

        // Determine the role this location would play
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;
        $isExistingSource = $transfer->source_location_id === $location->id;
        $isExistingDestination = $transfer->destination_location_id === $location->id;

        // Check if location can join this transfer
        if (!$needsSource && !$needsDestination && !$isExistingSource && !$isExistingDestination) {
            return response()->json(['error' => 'This transfer is already fully assigned to other locations.'], 403);
        }

        return response()->json([
            'transfer' => [
                'id' => $transfer->id,
                'transfer_type' => $transfer->effective_transfer_type,
                'notes' => $transfer->notes,
                'source_location' => $transfer->sourceLocation,
                'destination_location' => $transfer->destinationLocation,
                'needs_source' => $needsSource,
                'needs_destination' => $needsDestination,
                'is_existing_source' => $isExistingSource,
                'is_existing_destination' => $isExistingDestination,
                'items' => $transfer->transferItems->map(fn ($ti) => [
                    'name' => $ti->sourceItem?->name,
                    'quantity' => $ti->quantity,
                ]),
                'quantity_requested' => $transfer->quantity_requested,
            ],
            'user_locations' => $userLocations->values(), // All locations user can join with
        ]);
    }

    /**
     * Show the join form for a transfer using a join token (public route).
     */
    public function showJoinByToken(string $token)
    {
        // Find the transfer by token
        $transfer = Transfer::byJoinToken($token)
            ->with(['sourceLocation', 'destinationLocation', 'transferItems.sourceItem', 'requestedBy'])
            ->first();

        if (!$transfer) {
            return Inertia::render('Transfers/JoinByToken', [
                'error' => 'Invalid or expired transfer link.',
                'transfer' => null,
                'userLocations' => collect(),
                'isAuthenticated' => auth()->check(),
            ]);
        }

        // If user is not authenticated, store the intended URL and show login prompt
        if (!auth()->check()) {
            // Store the intended URL in the session for redirect after login
            session()->put('url.intended', request()->fullUrl());

            return Inertia::render('Transfers/JoinByToken', [
                'error' => null,
                'transfer' => [
                    'id' => $transfer->id,
                    'transfer_type' => $transfer->effective_transfer_type,
                    'notes' => $transfer->notes,
                    'source_location' => $transfer->sourceLocation,
                    'destination_location' => $transfer->destinationLocation,
                    'needs_source' => $transfer->source_location_id === null,
                    'needs_destination' => $transfer->destination_location_id === null,
                    'items' => $transfer->transferItems->map(fn ($ti) => [
                        'name' => $ti->sourceItem?->name,
                        'quantity' => $ti->quantity,
                    ]),
                    'quantity_requested' => $transfer->quantity_requested,
                    'requested_by' => $transfer->requestedBy->name,
                    'created_at' => $transfer->created_at,
                    'join_token' => $transfer->join_token,
                    'expires_at' => $transfer->join_token_expires_at,
                ],
                'userLocations' => collect(),
                'isAuthenticated' => false,
            ]);
        }

        // User is authenticated - get their locations with role information
        // For global admins, they can access ALL locations
        // For regular users, only get locations they're members of
        $user = auth()->user();
        if ($user->isAdmin()) {
            $allUserLocations = \App\Models\Location::orderBy('name')
                ->select(['id', 'name'])
                ->get();
        } else {
            $allUserLocations = $user->locations()
                ->select(['locations.id', 'locations.name'])
                ->get();
        }

        $userLocations = $allUserLocations
            ->map(function ($loc) use ($transfer) {
                // Determine the role each location would play
                $needsSource = $transfer->source_location_id === null;
                $needsDestination = $transfer->destination_location_id === null;
                $isExistingSource = $transfer->source_location_id === $loc->id;
                $isExistingDestination = $transfer->destination_location_id === $loc->id;

                // Determine if this location can join
                $canJoin = $needsSource || $needsDestination || $isExistingSource || $isExistingDestination;

                // Determine the role this location would have
                $role = null;
                if ($isExistingSource) {
                    $role = 'existing_source';
                } elseif ($isExistingDestination) {
                    $role = 'existing_destination';
                } elseif ($needsSource) {
                    $role = 'new_source';
                } elseif ($needsDestination) {
                    $role = 'new_destination';
                }

                return [
                    'id' => $loc->id,
                    'name' => $loc->name,
                    'can_join' => $canJoin,
                    'role' => $role,
                ];
            })
            ->filter(fn ($loc) => $loc['can_join']); // Only return locations that can join

        // Auto-redirect ONLY if user belongs to exactly ONE location total (not just one that can join)
        // This ensures multi-location users always see the selection page, even if only one location can join
        if ($allUserLocations->count() === 1 && $userLocations->count() === 1) {
            $location = $userLocations->first();

            // Redirect directly to the join form for this location with the token
            return redirect()->route('locations.transfers.join', $location['id'])
                ->with('token', $token);
        }

        // Determine what's needed
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;

        return Inertia::render('Transfers/JoinByToken', [
            'error' => null,
            'transfer' => [
                'id' => $transfer->id,
                'transfer_type' => $transfer->effective_transfer_type,
                'notes' => $transfer->notes,
                'source_location' => $transfer->sourceLocation,
                'destination_location' => $transfer->destinationLocation,
                'needs_source' => $needsSource,
                'needs_destination' => $needsDestination,
                'items' => $transfer->transferItems->map(fn ($ti) => [
                    'name' => $ti->sourceItem?->name,
                    'quantity' => $ti->quantity,
                ]),
                'quantity_requested' => $transfer->quantity_requested,
                'requested_by' => $transfer->requestedBy->name,
                'created_at' => $transfer->created_at,
                'join_token' => $transfer->join_token,
                'expires_at' => $transfer->join_token_expires_at,
            ],
            'userLocations' => $userLocations->values(),
            'isAuthenticated' => true,
        ]);
    }

    /**
     * Join a transfer using a join token or pairing code.
     *
     * Supports both single-item (legacy) and multi-item formats:
     * - Legacy: item_id + quantity (single item)
     * - Multi-item: items[] array with each item having item_id, quantity, and transfer type
     */
    public function joinWithPairingCode(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        // Determine if multi-item format is being used
        $isMultiItem = $request->has('items') && is_array($request->input('items'));

        // Accept either token (new 64-char) or pairing_code (old 6-char) for backward compatibility
        $rules = [
            'token' => 'nullable|string|min:6',
            'pairing_code' => 'nullable|string|size:6',
            // Receipt configuration (for joining as receiver)
            'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
            'merge_with_item_id' => 'nullable|exists:items,id',
            'new_item_name' => 'nullable|string|max:255',
            'new_item_sku' => 'nullable|string|max:255',
            'new_item_price' => 'nullable|numeric|min:0',
            'new_item_notes' => 'nullable|string',
        ];

        if ($isMultiItem) {
            // Multi-item format
            $rules['items'] = 'nullable|array';
            $rules['items.*.item_id'] = 'required|exists:items,id';
            $rules['items.*.quantity'] = 'required|integer|min:1';
            $rules['items.*.transfer_type'] = 'required|in:permanent,loan';
            $rules['items.*.expected_return_at'] = 'nullable|date|after:now';
        } else {
            // Legacy single-item format
            $rules['item_id'] = 'nullable|exists:items,id';
            $rules['quantity'] = 'nullable|integer|min:1';
            $rules['transfer_type'] = 'nullable|in:permanent,loan';
            $rules['expected_return_at'] = 'nullable|date|after:now';
        }

        $validated = $request->validate($rules);

        // Convert legacy format to items array for unified processing
        if (!$isMultiItem && isset($validated['item_id']) && isset($validated['quantity'])) {
            $validated['items'] = [[
                'item_id' => $validated['item_id'],
                'quantity' => $validated['quantity'],
                'transfer_type' => $validated['transfer_type'] ?? 'permanent',
                'expected_return_at' => $validated['expected_return_at'] ?? null,
            ]];
        }

        // Use token if provided, otherwise fall back to pairing_code
        $token = $validated['token'] ?? strtoupper($validated['pairing_code'] ?? '');

        if (!$token) {
            return back()->withErrors(['pairing_code' => 'Please provide a join code.']);
        }

        // Find the transfer with this token
        $transfer = Transfer::byJoinToken($token)->first();

        if (!$transfer) {
            return back()->withErrors(['pairing_code' => 'Invalid or expired join link.']);
        }

        // Determine how this location fits into the transfer
        $needsSource = $transfer->source_location_id === null;
        $needsDestination = $transfer->destination_location_id === null;
        $isExistingSource = $transfer->source_location_id === $location->id;
        $isExistingDestination = $transfer->destination_location_id === $location->id;

        // Check if location can join this transfer
        if (!$needsSource && !$needsDestination && !$isExistingSource && !$isExistingDestination) {
            return back()->withErrors(['pairing_code' => 'This transfer is already assigned to other locations.']);
        }

        DB::beginTransaction();
        try {
            if ($needsSource) {
                // Receiver-initiated transfer: this location becomes the source (sender)
                // Sender needs to provide items and quantities
                $items = $validated['items'] ?? [];

                if (empty($items)) {
                    DB::rollBack();
                    return back()->withErrors(['item_id' => 'Please select at least one item to send.']);
                }

                // Validate all items first
                $totalQuantity = 0;
                $validatedItems = [];
                $usedLegacyFormat = !$isMultiItem;

                foreach ($items as $index => $itemData) {
                    $item = Item::findOrFail($itemData['item_id']);

                    // Use legacy error keys if legacy format was used
                    $itemIdKey = $usedLegacyFormat ? 'item_id' : "items.{$index}.item_id";
                    $quantityKey = $usedLegacyFormat ? 'quantity' : "items.{$index}.quantity";

                    if ($item->location_id !== $location->id) {
                        DB::rollBack();
                        return back()->withErrors([$itemIdKey => "Item '{$item->name}' does not belong to this location."]);
                    }
                    if ($item->available_quantity < $itemData['quantity']) {
                        DB::rollBack();
                        return back()->withErrors([$quantityKey => "Cannot transfer {$itemData['quantity']} units of '{$item->name}'. Only {$item->available_quantity} units available."]);
                    }

                    $validatedItems[] = [
                        'item' => $item,
                        'quantity' => $itemData['quantity'],
                        'transfer_type' => $itemData['transfer_type'] ?? 'permanent',
                        'expected_return_at' => $itemData['expected_return_at'] ?? null,
                    ];
                    $totalQuantity += $itemData['quantity'];
                }

                // Set this location as source
                $transfer->update([
                    'source_location_id' => $location->id,
                    'quantity_requested' => $totalQuantity,
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);

                // Create transfer items
                foreach ($validatedItems as $validatedItem) {
                    TransferItem::create([
                        'transfer_id' => $transfer->id,
                        'source_item_id' => $validatedItem['item']->id,
                        'quantity' => $validatedItem['quantity'],
                        'transfer_type' => $validatedItem['transfer_type'],
                        'expected_return_at' => $validatedItem['expected_return_at'],
                    ]);

                    // Log history for each item
                    ItemHistory::log(
                        $validatedItem['item'],
                        'transfer_joined',
                        $request->user(),
                        null,
                        "{$location->name} joined as sender via pairing code (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // Refresh to get updated approval status before checking
                $transfer->refresh();

                // Only notify receiver if they haven't approved yet AND both parties aren't already approved
                // If both parties have approved, we'll send TransferApprovedNotification below instead
                if (!$transfer->receiver_approved_at && !$transfer->isBothPartiesApproved()) {
                    $this->sendApprovalNotification($transfer, 'receiver');
                }
            } elseif ($needsDestination) {
                // Sender-initiated transfer: this location becomes the destination (receiver)
                // Prepare receipt configuration data if provided
                $receiptConfig = [];
                if (isset($validated['completion_option'])) {
                    $receiptConfig = [
                        'completion_option' => $validated['completion_option'],
                        'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                        'new_item_name' => $validated['new_item_name'] ?? null,
                        'new_item_sku' => $validated['new_item_sku'] ?? null,
                        'new_item_price' => $validated['new_item_price'] ?? null,
                        'new_item_notes' => $validated['new_item_notes'] ?? null,
                        'receipt_configured_at' => now(),
                        'receipt_configured_by_user_id' => $request->user()->id,
                    ];
                }

                $transfer->update(array_merge([
                    'destination_location_id' => $location->id,
                    'receiver_approved_at' => now(),
                    'receiver_approved_by_user_id' => $request->user()->id,
                ], $receiptConfig));

                // Log history for existing items
                $sourceItem = $transfer->transferItems->first()?->sourceItem;
                if ($sourceItem) {
                    ItemHistory::log(
                        $sourceItem,
                        'transfer_joined',
                        $request->user(),
                        null,
                        "{$location->name} joined as receiver via pairing code (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // Refresh to get updated approval status before checking
                $transfer->refresh();

                // Only notify sender if they haven't approved yet AND both parties aren't already approved
                // If both parties have approved, we'll send TransferApprovedNotification below instead
                if (!$transfer->sender_approved_at && !$transfer->isBothPartiesApproved()) {
                    $this->sendApprovalNotification($transfer, 'sender');
                }
            } elseif ($isExistingSource && !$transfer->sender_approved_at) {
                // Source is already this location, just approve
                $transfer->update([
                    'sender_approved_at' => now(),
                    'sender_approved_by_user_id' => $request->user()->id,
                ]);
            } elseif ($isExistingDestination && !$transfer->receiver_approved_at) {
                // Destination is already this location, just approve
                // Prepare receipt configuration data if provided
                $receiptConfig = [];
                if (isset($validated['completion_option'])) {
                    $receiptConfig = [
                        'completion_option' => $validated['completion_option'],
                        'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                        'new_item_name' => $validated['new_item_name'] ?? null,
                        'new_item_sku' => $validated['new_item_sku'] ?? null,
                        'new_item_price' => $validated['new_item_price'] ?? null,
                        'new_item_notes' => $validated['new_item_notes'] ?? null,
                        'receipt_configured_at' => now(),
                        'receipt_configured_by_user_id' => $request->user()->id,
                    ];
                }

                $transfer->update(array_merge([
                    'receiver_approved_at' => now(),
                    'receiver_approved_by_user_id' => $request->user()->id,
                ], $receiptConfig));
            }

            // Check if both parties have now approved
            $transfer->refresh();
            if ($transfer->sender_approved_at && $transfer->receiver_approved_at && $transfer->source_location_id && $transfer->destination_location_id) {
                // Calculate total approved quantity from individual transfer items
                // This preserves each item's quantity instead of using transfer-level quantity_requested
                $totalApprovedQuantity = $transfer->transferItems->sum('quantity');

                $transfer->update([
                    'quantity_approved' => $totalApprovedQuantity,
                    'approved_by_user_id' => $request->user()->id,
                    'status' => 'approved',
                ]);

                // Update transfer items: set quantity_approved to match each item's quantity
                // This preserves per-item quantities for multi-item transfers
                foreach ($transfer->transferItems as $transferItem) {
                    $transferItem->update([
                        'quantity_approved' => $transferItem->quantity,
                    ]);
                }

                $transfer->refresh();

                // Note: Join token transfers are exclusively for ad-hoc (non-trusted) transfers,
                // so no trust charge is applied here. Trust charges only apply to trusted transfers.

                // Adjust inventory now that transfer is approved (for permanent transfers)
                $this->adjustInventoryOnApproval($transfer, $request->user());

                // Send approval notification to source location managers
                // Only send when both parties have approved (transfer is fully approved)
                $this->sendTransferApprovedNotification($transfer);

                // If receipt is pre-configured, auto-complete the transfer
                if ($transfer->hasReceiptConfiguration()) {
                    $this->autoCompleteWithConfiguration($transfer, $request->user());
                    $transfer->refresh();
                }
            }

            DB::commit();

            // Determine success message based on transfer status and type
            if ($transfer->status === 'completed') {
                $message = 'Transfer joined, approved, and completed! Items have been received.';
            } elseif ($transfer->status === 'approved') {
                $message = 'Transfer joined and fully approved! You can now complete the transfer to receive the items.';
            } else {
                $message = 'Successfully joined transfer. Waiting for the other party to approve.';
            }

            // If the joiner is the receiver on an ad-hoc transfer and receipt isn't configured yet,
            // take them to the dedicated configuration step first.
            $redirectRoute = 'locations.transfers.show';
            if ($transfer->destination_location_id === $location->id
                && !$transfer->is_trusted_transfer
                && !$transfer->receipt_configured_at) {
                $redirectRoute = 'locations.transfers.configure-receipt';
            }

            return redirect()->route($redirectRoute, [$location, $transfer])
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to join transfer', ['exception' => $e, 'transfer_id' => $transfer->id]);
            return back()->withErrors(['error' => 'Failed to join transfer. Please try again.']);
        }
    }

    /**
     * Send approval request notification to the appropriate location managers.
     *
     * @param Transfer $transfer The transfer that needs approval
     * @param string $approvalType Either 'sender' or 'receiver' to indicate who needs to approve
     * @return void
     */
    protected function sendApprovalNotification(Transfer $transfer, string $approvalType): void
    {
        // Eager load transfer items and their source items for the notification
        $transfer->load('transferItems.sourceItem');

        // Determine which location needs to approve
        if ($approvalType === 'sender') {
            // Notify source location managers
            if (!$transfer->source_location_id) {
                return; // Can't notify if source location is not set yet
            }

            $location = Location::find($transfer->source_location_id);
            if (!$location) {
                return;
            }

            $managers = $location->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->get();

        } else {
            // Notify destination location managers
            if (!$transfer->destination_location_id) {
                return; // Can't notify if destination location is not set yet
            }

            $location = Location::find($transfer->destination_location_id);
            if (!$location) {
                return;
            }

            $managers = $location->users()
                ->wherePivotIn('role', ['admin', 'inventory_manager'])
                ->get();
        }

        // Send notification to each manager
        foreach ($managers as $manager) {
            try {
                $manager->notify(new TransferRequestNotification($transfer, $approvalType));
            } catch (\Throwable $e) {
                // Log the error but continue sending to other managers
                \Log::channel('notifications')->error('Failed to send transfer approval notification', [
                    'transfer_id' => $transfer->id,
                    'manager_id' => $manager->id,
                    'approval_type' => $approvalType,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }

    /**
     * Send transfer approved notification to source location managers.
     */
    private function sendTransferApprovedNotification(Transfer $transfer): void
    {
        // Notify source location managers (the requester)
        if (!$transfer->source_location_id) {
            return; // Can't notify if source location is not set
        }

        $location = Location::find($transfer->source_location_id);
        if (!$location) {
            return;
        }

        $managers = $location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        // Send notification to each manager
        foreach ($managers as $manager) {
            try {
                $manager->notify(new \App\Notifications\TransferApprovedNotification($transfer));
            } catch (\Throwable $e) {
                // Log the error but continue sending to other managers
                \Log::channel('notifications')->error('Failed to send transfer approved notification', [
                    'transfer_id' => $transfer->id,
                    'manager_id' => $manager->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }

    /**
     * Send transfer rejected notification to source location managers.
     */
    private function sendTransferRejectedNotification(Transfer $transfer): void
    {
        // Notify source location managers (the requester)
        if (!$transfer->source_location_id) {
            return; // Can't notify if source location is not set
        }

        $location = Location::find($transfer->source_location_id);
        if (!$location) {
            return;
        }

        $managers = $location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        // Send notification to each manager
        foreach ($managers as $manager) {
            try {
                $manager->notify(new \App\Notifications\TransferRejectedNotification($transfer));
            } catch (\Throwable $e) {
                // Log the error but continue sending to other managers
                \Log::channel('notifications')->error('Failed to send transfer rejected notification', [
                    'transfer_id' => $transfer->id,
                    'manager_id' => $manager->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }

    /**
     * Apply trust charge when a transfer is approved (both parties have approved).
     * This updates the trust balance immediately upon approval, before completion.
     *
     * @param Transfer $transfer The transfer that was just approved
     * @param User $user The user who performed the approval action
     * @return void
     */
    protected function applyTrustChargeOnApproval(Transfer $transfer, User $user): void
    {
        // Only apply charge if transfer is approved
        if ($transfer->status !== 'approved') {
            return;
        }

        // Skip if charge has already been applied
        if ($transfer->trust_relationship_transaction_id) {
            return;
        }

        // Get the effective charge amount
        $effectiveChargeAmount = $transfer->getEffectiveChargeAmount();

        // Skip if no charge amount
        if ($effectiveChargeAmount <= 0) {
            return;
        }

        // Use TransferService to apply the charge
        $transferService = new TransferService();
        $transferService->applyTrustCharge($transfer, $user, $effectiveChargeAmount);
    }

    /**
     * Adjust inventory quantities when transfer is approved.
     * This is called when both parties have approved the transfer.
     * For permanent transfers, the sender's quantity_on_hand is reduced immediately.
     * For loans, inventory is NOT adjusted (tracked via checkouts instead).
     *
     * @param Transfer $transfer The transfer that was just approved
     * @param User $user The user who performed the approval action
     * @return void
     */
    protected function adjustInventoryOnApproval(Transfer $transfer, User $user): void
    {
        // Only adjust inventory if transfer is approved
        if ($transfer->status !== 'approved') {
            return;
        }

        // Guard: Check if inventory has already been adjusted for this transfer
        // by looking for existing 'quantity_adjusted' history entries for this transfer
        $firstTransferItem = $transfer->transferItems->first();
        if ($firstTransferItem && $firstTransferItem->sourceItem) {
            $existingAdjustment = ItemHistory::where('item_id', $firstTransferItem->sourceItem->id)
                ->where('event_type', 'quantity_adjusted')
                ->whereJsonContains('metadata->transfer_id', $transfer->id)
                ->exists();

            if ($existingAdjustment) {
                \Log::info('Inventory already adjusted for transfer, skipping', [
                    'transfer_id' => $transfer->id,
                    'source_item_id' => $firstTransferItem->sourceItem->id,
                ]);
                return;
            }
        }

        // Process each transfer item
        foreach ($transfer->transferItems as $transferItem) {
            $sourceItem = $transferItem->sourceItem;
            if (!$sourceItem) {
                continue;
            }

            $quantityApproved = $transferItem->quantity_approved ?? $transferItem->quantity;
            $isLoan = $transferItem->isLoan();

            // For permanent transfers, reduce quantity from source item immediately upon approval.
            // This ensures the sender's inventory accurately reflects available items.
            // For loans, we do NOT reduce quantity_on_hand - the item stays at source
            // but will be tracked as "checked out" via ItemCheckout when completed.
            if (!$isLoan) {
                $sourceItem->adjustQuantity(-$quantityApproved, 'Approved transfer to ' . $transfer->destinationLocation->name);

                // Check if source item is now low on stock and send notifications
                $sourceItem->checkAndNotifyLowStock();

                // Log history for the inventory adjustment
                ItemHistory::log(
                    $sourceItem,
                    'quantity_adjusted',
                    $user,
                    -$quantityApproved,
                    "Inventory reduced upon transfer approval to {$transfer->destinationLocation->name} (Transfer #{$transfer->id})",
                    ['transfer_id' => $transfer->id, 'transfer_item_id' => $transferItem->id]
                );
            }
        }
    }
}
