<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Services\TransferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TransferController extends Controller
{
    public function __construct(
        protected TransferService $transferService
    ) {}

    /**
     * Get destination items with vendor item numbers and SKUs for searchable dropdown.
     * Returns items with id, name, sku, quantity_on_hand, price, and vendor_item_numbers (includes both item_number and vendor_sku).
     *
     * @return array<int, array{id: int, name: string, sku: string|null, quantity_on_hand: int, price: string|null, vendor_item_numbers: array<string>}>
     */
    protected function getDestinationItemsWithVendors(int $locationId): array
    {
        return Item::where('location_id', $locationId)
            ->with(['vendors' => function ($query) {
                $query->select('vendors.id', 'vendors.name')
                    ->withPivot('item_number', 'vendor_sku');
            }, 'storageLocations'])
            ->select(['id', 'name', 'sku', 'quantity_on_hand', 'price', 'quantity_split_by_location'])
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
                    // For items tracked per storage location: where merged stock can go.
                    ...$item->storageLocationChoicePayload(),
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
                'requestedBy.locations',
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

        $canManageInventory = Gate::allows('manageInventory', $location);
        $isGlobalAdmin = auth()->user()->isAdmin();

        if ($request->boolean('action_required')) {
            if (! $canManageInventory) {
                $query->whereRaw('1 = 0');
            } else {
                $matchingIds = $this->findTransferIdsRequiringUserAction(clone $query, $location, $canManageInventory, $isGlobalAdmin);
                $query->whereIn('id', $matchingIds);
            }
        }

        $transfers = $query->orderBy('created_at', 'desc')->paginate(20)->withQueryString();

        $transfers->through(function (Transfer $transfer) use ($location, $canManageInventory, $isGlobalAdmin) {
            return array_merge($transfer->toArray(), [
                'action_required' => $this->transferRequiresUserAction($transfer, $location, $canManageInventory, $isGlobalAdmin),
            ]);
        });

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
            'filters' => $request->only(['status', 'type', 'direction', 'partner_location', 'action_required']),
            'partnerLocations' => $partnerLocations,
            'availableStatuses' => $availableStatuses,
            'availableDirections' => $availableDirections,
            'canManageInventory' => $canManageInventory,
        ]);
    }

    /**
     * Collect transfer IDs matching the given query that require an action from the current user
     * (same rules as the transfer show page banners).
     *
     * @return array<int, int>
     */
    protected function findTransferIdsRequiringUserAction(Builder $query, Location $location, bool $canManageInventory, bool $isGlobalAdmin): array
    {
        $ids = [];
        (clone $query)->chunkById(100, function ($transfers) use ($location, $canManageInventory, $isGlobalAdmin, &$ids) {
            foreach ($transfers as $transfer) {
                if ($this->transferRequiresUserAction($transfer, $location, $canManageInventory, $isGlobalAdmin)) {
                    $ids[] = $transfer->id;
                }
            }
        });

        return $ids;
    }

    /**
     * Whether the transfer show page would show an "action required" style prompt for this user at this location.
     */
    protected function transferRequiresUserAction(Transfer $transfer, Location $location, bool $canManageInventory, bool $isGlobalAdmin): bool
    {
        if (! $canManageInventory || $transfer->status !== 'pending') {
            return false;
        }

        $isSource = $transfer->source_location_id === $location->id;
        $isDestination = $transfer->destination_location_id === $location->id;
        if (! $isSource && ! $isDestination) {
            return false;
        }

        $receiverHasApproved = $transfer->receiver_approved_at !== null;
        $sourceItem = $transfer->transferItems->first()?->sourceItem;

        $isSenderInitiated = false;
        if ($transfer->relationLoaded('requestedBy') && $transfer->requestedBy?->relationLoaded('locations')) {
            if ($transfer->source_location_id) {
                $isSenderInitiated = $transfer->requestedBy->locations->contains('id', $transfer->source_location_id);
            }
        }

        $canSenderApprove = $isSource && ! $transfer->sender_approved_at
            && ($transfer->is_trusted_transfer || $transfer->destination_location_id !== null);
        $canReceiverApprove = $isDestination && ! $transfer->receiver_approved_at
            && ($transfer->is_trusted_transfer || $transfer->source_location_id !== null);

        $canComplete = $canManageInventory && ($isDestination || $isGlobalAdmin) && (
            $transfer->status === 'approved'
            || ($transfer->status === 'pending' && $receiverHasApproved)
            || ($transfer->status === 'pending' && $isSenderInitiated && $sourceItem)
            || ($transfer->status === 'pending' && ! $isSenderInitiated && $transfer->sender_approved_at && $sourceItem)
        );

        $senderChargeSetting = null;
        if ($transfer->is_trusted_transfer && $transfer->source_location_id && $transfer->destination_location_id) {
            $trustRelationship = TrustRelationship::betweenLocations($transfer->source_location_id, $transfer->destination_location_id)
                ->active()->first();
            if ($trustRelationship) {
                $senderChargeSetting = $trustRelationship->getChargeSettingForSender($transfer->source_location_id);
            }
        }
        $pricingEnabled = $transfer->is_trusted_transfer && $senderChargeSetting && in_array($senderChargeSetting, ['always', 'ask'], true);

        $shouldShowPriceConfirmation = $transfer->is_trusted_transfer && $pricingEnabled
            && $transfer->status === 'pending'
            && $isSource && ! $transfer->sender_approved_at
            && $transfer->source_location_id && $transfer->destination_location_id;

        $hasPendingPriceOverride = (bool) $transfer->awaiting_price_override_approval;
        $canApprovePriceOverride = $isDestination && $canManageInventory && $transfer->awaiting_price_override_approval && $transfer->status === 'pending';

        $needsUnifiedReceiverApproval = $canReceiverApprove && $hasPendingPriceOverride && $isDestination && $canApprovePriceOverride && $transfer->status === 'pending';

        $needsReceiptConfig = ! $transfer->is_trusted_transfer && $isDestination && $transfer->status === 'pending'
            && ! $transfer->receipt_configured_at && $canComplete;

        if ($canSenderApprove && ! $shouldShowPriceConfirmation) {
            return true;
        }
        if ($shouldShowPriceConfirmation) {
            return true;
        }
        if ($needsUnifiedReceiverApproval) {
            return true;
        }
        if ($canReceiverApprove && ! $needsReceiptConfig && ! $needsUnifiedReceiverApproval) {
            return true;
        }
        if ($needsReceiptConfig) {
            return true;
        }
        if ($hasPendingPriceOverride && $isDestination && $canApprovePriceOverride && ! $needsUnifiedReceiverApproval) {
            return true;
        }

        return false;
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
        // (storageLocations: robot stock is subtracted from available, and items tracked per
        // storage location offer a "take from" choice).
        $items = $location->items()
            ->with([
                'vendors',
                'storageLocations',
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
                },
            ])
            ->orderBy('name')
            ->get();

        // Hide appended attributes and eager-loaded relations not needed on transfer pages
        // to avoid N+1 queries and prevent internal data from leaking into JSON responses
        $items->each->makeHidden(['on_order_quantity', 'storage_location_display', 'storageLocations']);

        // Where outgoing stock can be taken from, for items tracked per storage location.
        $items->each(fn (Item $item) => $item->setAttribute('source_storage_location_choices', $item->sourceStorageLocationChoices()));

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
            if (! $rel->requestedLocation) {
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
            if (! $rel->requesterLocation) {
                continue;
            }

            $otherLocationId = $rel->requester_location_id;
            if (! isset($trustedLocationsData[$otherLocationId])) {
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
            ->map(fn ($loc) => [
                'id' => $loc->id,
                'name' => $loc->name,
            ])
            ->values()
            ->toArray();

        // Get items from this location (for outgoing transfers) with vendor relationships
        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries
        // (storageLocations: robot stock is subtracted from available, and items tracked per
        // storage location offer a "take from" choice).
        $items = $location->items()
            ->with([
                'vendors',
                'storageLocations',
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
                },
            ])
            ->orderBy('name')
            ->get();

        // Hide appended attributes and eager-loaded relations not needed on transfer pages
        // to avoid N+1 queries and prevent internal data from leaking into JSON responses
        $items->each->makeHidden(['on_order_quantity', 'storage_location_display', 'storageLocations']);

        // Where outgoing stock can be taken from, for items tracked per storage location.
        $items->each(fn (Item $item) => $item->setAttribute('source_storage_location_choices', $item->sourceStorageLocationChoices()));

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
            if (! $rel->requestedLocation) {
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
            if (! $rel->requesterLocation) {
                continue;
            }

            $otherLocationId = $rel->requester_location_id;
            if (! isset($trustedLocationsData[$otherLocationId])) {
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
        if ($request->has('item_id') && ! $request->has('direction')) {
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
                if (! empty($trustedEligibleLocationIds)) {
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
            if (! $preselectedDirection && isset($cartData['direction'])) {
                $preselectedDirection = $cartData['direction'];
            }
            if (! $preselectedOtherLocationId && isset($cartData['other_location_id'])) {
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
        $hasTrust = \App\Models\TrustRelationship::betweenLocations($location, $sourceLocation)
            ->active()->exists();

        if (! $hasTrust) {
            return response()->json(['error' => 'No trust relationship with this location.'], 403);
        }

        // Get all items with appended attributes (available_quantity, checked_out_quantity) and vendor relationships
        // Eager load relationships needed for available_quantity calculation to prevent N+1 queries.
        // storageLocations is omitted: the JSON payload maps explicit fields only (no storage display).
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
                },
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
        $usedLegacyFormat = ! $isMultiItem && ($request->has('item_id') || $request->has('quantity'));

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
                            if ($request->input('direction') === 'outgoing' && (! is_array($value) || count($value) < 1)) {
                                $fail('The items field must have at least 1 items.');
                            }
                        },
                    ],
                    'items.*.item_id' => 'required|exists:items,id',
                    'items.*.quantity' => 'required|integer|min:1',
                    // Per-item transfer type
                    'items.*.transfer_type' => 'required|in:permanent,loan',
                    'items.*.expected_return_at' => 'nullable|date|after:now',
                    // Where the sender takes stock from (items tracked per storage location)
                    'items.*.source_storage_location_id' => 'nullable|integer',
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
                    'other_location_id' => 'required|exists:locations,id|different:'.$location->id,
                    'items' => 'required|array|min:1',
                    'items.*.item_id' => 'required|exists:items,id',
                    'items.*.quantity' => 'required|integer|min:1',
                    // Per-item transfer type
                    'items.*.transfer_type' => 'required|in:permanent,loan',
                    'items.*.expected_return_at' => 'nullable|date|after:now',
                    // Where the sender takes stock from (items tracked per storage location)
                    'items.*.source_storage_location_id' => 'nullable|integer',
                    // Per-item receipt configuration
                    'items.*.completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
                    'items.*.merge_with_item_id' => 'nullable|exists:items,id',
                    'items.*.destination_storage_location_id' => 'nullable|integer',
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
                    'other_location_id' => 'required|exists:locations,id|different:'.$location->id,
                    'item_id' => 'required|exists:items,id',
                    'quantity' => 'required|integer|min:1',
                    // Transfer type (legacy single-item or fallback)
                    'transfer_type' => 'required|in:permanent,loan',
                    'expected_return_at' => 'nullable|date|after:now',
                    'notes' => 'nullable|string',
                    // Receipt configuration (for incoming transfers only) - legacy single item
                    'completion_option' => 'nullable|in:merge_suggested,merge_manual,create_new',
                    'merge_with_item_id' => 'nullable|exists:items,id',
                    'destination_storage_location_id' => 'nullable|integer',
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
            if (! $isMultiItem && isset($validated['item_id']) && isset($validated['quantity'])) {
                $validated['items'] = [[
                    'item_id' => $validated['item_id'],
                    'quantity' => $validated['quantity'],
                    // Per-item transfer type (use transfer-level for legacy format)
                    'transfer_type' => $validated['transfer_type'] ?? 'permanent',
                    'expected_return_at' => $validated['expected_return_at'] ?? null,
                    'completion_option' => $validated['completion_option'] ?? null,
                    'merge_with_item_id' => $validated['merge_with_item_id'] ?? null,
                    'destination_storage_location_id' => $validated['destination_storage_location_id'] ?? null,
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

                        try {
                            $sourceStorageLocation = $item->resolveSourceStorageLocation(
                                isset($itemData['source_storage_location_id']) ? (int) $itemData['source_storage_location_id'] : null,
                                (int) $itemData['quantity'],
                                "items.{$index}.source_storage_location_id"
                            );
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            DB::rollBack();

                            return back()->withErrors($e->errors());
                        }

                        // Get per-item transfer type (required for each item)
                        $itemTransferType = $itemData['transfer_type'] ?? 'permanent';
                        $itemExpectedReturn = $itemData['expected_return_at'] ?? null;

                        $validatedItems[] = [
                            'item' => $item,
                            'quantity' => $itemData['quantity'],
                            'transfer_type' => $itemTransferType,
                            'expected_return_at' => $itemExpectedReturn,
                            'source_storage_location_id' => $sourceStorageLocation?->id,
                        ];
                        $totalQuantity += $itemData['quantity'];
                    }

                    if ($stockError = $this->transferService->lockAndCheckNewLines($validatedItems)) {
                        DB::rollBack();

                        return back()->withErrors(['items' => $stockError]);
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
                            'source_storage_location_id' => $validatedItem['source_storage_location_id'],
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
                        : 'Transfer created! Share the link with the recipient to complete the transfer.';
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

                    $successMessage = 'Transfer request created! Share the link with the sender to complete the transfer.';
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

                    // A chosen source location must be one of the item's non-robot locations with
                    // enough available there.
                    try {
                        $sourceStorageLocation = $item->resolveSourceStorageLocation(
                            isset($itemData['source_storage_location_id']) ? (int) $itemData['source_storage_location_id'] : null,
                            (int) $itemData['quantity'],
                            "items.{$index}.source_storage_location_id"
                        );
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        DB::rollBack();

                        return back()->withErrors($e->errors());
                    }

                    // A pre-chosen "receive into" location must belong to the destination team.
                    if (! empty($itemData['completion_option']) && ! empty($itemData['destination_storage_location_id'])) {
                        try {
                            $this->transferService->validateDestinationStorageLocation(
                                $destinationLocation ?? Location::findOrFail($destinationLocationId),
                                $itemData['completion_option'],
                                isset($itemData['merge_with_item_id']) ? (int) $itemData['merge_with_item_id'] : null,
                                (int) $itemData['destination_storage_location_id'],
                                $usedLegacyFormat ? 'destination_storage_location_id' : "items.{$index}.destination_storage_location_id"
                            );
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            DB::rollBack();

                            return back()->withErrors($e->errors());
                        }
                    }

                    // Get per-item transfer type (required for each item)
                    $itemTransferType = $itemData['transfer_type'] ?? 'permanent';
                    $itemExpectedReturn = $itemData['expected_return_at'] ?? null;

                    $validatedItems[] = [
                        'item' => $item,
                        'quantity' => $itemData['quantity'],
                        'transfer_type' => $itemTransferType,
                        'expected_return_at' => $itemExpectedReturn,
                        'source_storage_location_id' => $sourceStorageLocation?->id,
                        'completion_option' => $itemData['completion_option'] ?? null,
                        'merge_with_item_id' => $itemData['merge_with_item_id'] ?? null,
                        'destination_storage_location_id' => $itemData['destination_storage_location_id'] ?? null,
                        'new_item_name' => $itemData['new_item_name'] ?? null,
                        'new_item_sku' => $itemData['new_item_sku'] ?? null,
                        'new_item_price' => $itemData['new_item_price'] ?? null,
                        'new_item_notes' => $itemData['new_item_notes'] ?? null,
                    ];
                    $totalQuantity += $itemData['quantity'];
                }

                if ($stockError = $this->transferService->lockAndCheckNewLines($validatedItems)) {
                    DB::rollBack();

                    return back()->withErrors(['items' => $stockError]);
                }

                // Verify trust relationship exists
                $hasTrust = \App\Models\TrustRelationship::betweenLocations($sourceLocationId, $destinationLocationId)
                    ->active()->exists();

                if (! $hasTrust) {
                    DB::rollBack();

                    return back()->withErrors(['other_location_id' => 'No trust relationship with this location. Use pairing code for ad-hoc transfers.']);
                }

                // Determine if approval is required from the other party
                $requireApproval = $sourceLocation->require_transfer_approval || $destinationLocation->require_transfer_approval;

                // Initiator is always considered approved (implicit approval by creation)
                $isOutgoing = $validated['direction'] === 'outgoing';
                $initiatorIsSender = $isOutgoing;
                $initiatorIsReceiver = ! $isOutgoing;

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

                // Pricing (calculated_charge_amount, any override) is set after the transfer items
                // exist, from the prices saved on them; see below.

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
                    ], $receiptConfig));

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
                    ], $receiptConfig));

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
                        'source_storage_location_id' => $validatedItem['source_storage_location_id'],
                    ];

                    // Add per-item receipt configuration if provided
                    if ($validatedItem['completion_option']) {
                        $transferItemData['completion_option'] = $validatedItem['completion_option'];
                        $transferItemData['merge_with_item_id'] = $validatedItem['merge_with_item_id'];
                        $transferItemData['destination_storage_location_id'] = $validatedItem['destination_storage_location_id'];
                        $transferItemData['new_item_name'] = $validatedItem['new_item_name'];
                        $transferItemData['new_item_sku'] = $validatedItem['new_item_sku'];
                        $transferItemData['new_item_price'] = $validatedItem['new_item_price'];
                        $transferItemData['new_item_notes'] = $validatedItem['new_item_notes'];
                        $transferItemData['receipt_configured_at'] = now();
                    }

                    // If auto-approved, set quantity_approved
                    if (! $requireApproval) {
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
                            ? 'Trusted transfer created, awaiting approval from '.($initiatorIsSender ? $destinationLocation->name : $sourceLocation->name)." (Transfer #{$transfer->id})"
                            : "Trusted transfer auto-approved to {$destinationLocation->name} (Transfer #{$transfer->id})",
                        ['transfer_id' => $transfer->id]
                    );
                }

                // Save each line's current price, then work out the charge from those saved prices,
                // so calculated_charge_amount and the per-line prices always agree. Done for
                // sender- and receiver-initiated transfers, so getEffectiveChargeAmount() is set.
                $transfer->recordChargeUnitPrices();
                $transfer->load('transferItems.sourceItem');
                $calculatedAmount = $transfer->calculateTotalValue();

                // When the user chose to charge, the form sends the total they confirmed. If a
                // price changed since the form was loaded, don't silently charge a different
                // amount. Without a charge there's nothing confirmed to check.
                if (($validated['charge_applied'] ?? false)
                    && isset($validated['calculated_charge_amount'])
                    && abs((float) $validated['calculated_charge_amount'] - $calculatedAmount) > 0.01) {
                    DB::rollBack();

                    return back()->withErrors([
                        'items' => sprintf(
                            'Item prices changed while this transfer was being created: the total is now $%s, not $%s. Reload the page to review the new prices.',
                            number_format($calculatedAmount, 2),
                            number_format((float) $validated['calculated_charge_amount'], 2)
                        ),
                    ]);
                }

                $pricingConfig = ['calculated_charge_amount' => $calculatedAmount];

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

                $transfer->update($pricingConfig);

                // If transfer is auto-approved, apply trust charge and adjust inventory immediately
                if (! $requireApproval) {
                    $transfer->refresh();
                    $this->transferService->applyTrustChargeOnApproval($transfer, $request->user());
                    $this->transferService->adjustInventoryOnApproval($transfer, $request->user());

                    // If receipt is pre-configured, complete it immediately
                    if ($transfer->hasReceiptConfiguration()) {
                        $this->transferService->autoCompleteWithConfiguration($transfer, $request->user());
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
                    if ($initiatorIsSender && ! $transfer->receiver_approved_at) {
                        // Sender initiated, notify receiver (destination)
                        $this->transferService->sendApprovalNotification($transfer, 'receiver');
                    } elseif ($initiatorIsReceiver && ! $transfer->sender_approved_at) {
                        // Receiver initiated, notify sender (source)
                        $this->transferService->sendApprovalNotification($transfer, 'sender');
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
     * Display the specified transfer.
     */
    public function show(Request $request, Location $location, Transfer $transfer): Response
    {
        Gate::authorize('viewTransfers', $location);

        // Verify transfer involves this location
        // For ad-hoc transfers, one location may be null (awaiting pairing code)
        $involvesLocation = $transfer->source_location_id === $location->id
            || $transfer->destination_location_id === $location->id;

        if (! $involvesLocation) {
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
                    'destination_storage_location_id' => $transferItem->destination_storage_location_id,
                    'new_item_name' => $transferItem->new_item_name,
                    'new_item_sku' => $transferItem->new_item_sku,
                    'new_item_price' => $transferItem->new_item_price,
                    'new_item_notes' => $transferItem->new_item_notes,
                    'receipt_configured_at' => $transferItem->receipt_configured_at,
                    'suggested_match' => $itemSuggestedMatch,
                ];
            }

            // For backward compatibility, set suggestedMatch from first item
            if (! empty($transferItemsData) && $transferItemsData[0]['suggested_match']) {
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
            $trustRelationship = \App\Models\TrustRelationship::betweenLocations($location->id, $otherLocationId)
                ->active()->first();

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
            $transferValue = $transfer->calculateTotalValue();
        }

        // Determine approval permissions based on transfer status
        // For trusted transfers, the initiator auto-approves, and the other party may need to approve
        // For ad-hoc transfers, dual approval is required
        if ($transfer->status === 'pending' && $canManageInventory) {
            // The user can approve as sender if they are at source and sender hasn't approved yet
            // For ad-hoc transfers, also require that the receiver has joined (destination_location_id is set)
            $canSenderApprove = $isSource && ! $transfer->sender_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->destination_location_id !== null);

            // The user can approve as receiver if they are at destination and receiver hasn't approved yet
            // For ad-hoc transfers, also require that the sender has joined (source_location_id is set)
            $canReceiverApprove = $isDestination && ! $transfer->receiver_approved_at &&
                ($transfer->is_trusted_transfer || $transfer->source_location_id !== null);
        } else {
            $canSenderApprove = false;
            $canReceiverApprove = false;
        }

        // Destination can cancel pending, destination can send approved transfers back (a
        // return the sender has to accept, #231), admin can do either
        $pendingReturn = $transfer->status === 'approved' ? $transfer->pendingReturn() : null;
        $canCancel = $canManageInventory && in_array($transfer->status, ['pending', 'approved'])
            && ($isGlobalAdmin || $isDestination)
            && ! $transfer->isReturn() && ! $pendingReturn;

        // A return is accepted or rejected by the location the items go back to; it's never
        // approved or completed through the normal flow
        $canAcceptReturn = $transfer->isReturn() && $transfer->status === 'pending' && $canManageInventory
            && ($isDestination || $isGlobalAdmin);
        // The side that asked for the return can take it back until then
        $canWithdrawReturn = $transfer->isReturn() && $transfer->status === 'pending' && $canManageInventory && $isSource;
        if ($transfer->isReturn()) {
            $canSenderApprove = false;
            $canReceiverApprove = false;
        }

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
            ($transfer->status === 'pending' && ! $isSenderInitiated && $transfer->sender_approved_at && $sourceItem)
        ) && ! $transfer->isReturn() && ! $pendingReturn;

        // Add join_url to transfer if it has a join_token
        $transferData = $transfer->toArray();
        if ($transfer->join_token) {
            $transferData['join_url'] = $transfer->getJoinUrl();
        }

        // Get sender's charge setting for trusted transfers
        $senderChargeSetting = null;
        if ($transfer->is_trusted_transfer && $transfer->source_location_id && $transfer->destination_location_id) {
            $trustRelationship = \App\Models\TrustRelationship::betweenLocations($transfer->source_location_id, $transfer->destination_location_id)
                ->active()->first();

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
            'canSenderApprove' => $canSenderApprove,
            'sourceStorageLines' => $canSenderApprove ? $this->transferService->sourceStorageLines($transfer) : [],
            'canReceiverApprove' => $canReceiverApprove,
            'canCancel' => $canCancel,
            'canComplete' => $canComplete,
            'canAcceptReturn' => $canAcceptReturn,
            'canWithdrawReturn' => $canWithdrawReturn,
            'returnOfTransferId' => $transfer->return_of_transfer_id,
            'pendingReturnId' => $pendingReturn?->id,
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

        if (! $involvesLocation) {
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
}
