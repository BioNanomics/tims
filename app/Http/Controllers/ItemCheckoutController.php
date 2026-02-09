<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Services\SearchSynonymService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ItemCheckoutController extends Controller
{
    /**
     * Display all active checkouts for a location with optional overdue filter.
     */
    public function index(Request $request, Location $location): Response
    {
        Gate::authorize('view', $location);

        $overdueOnly = $request->boolean('overdue_only');

        $query = ItemCheckout::whereHas('item', function ($query) use ($location) {
            $query->where('location_id', $location->id);
        })
        ->with(['item.vendors', 'user', 'borrowingLocation', 'transferItem.transfer']);

        // Search across item fields, borrower name, location name, and notes
        if ($request->filled('search')) {
            $search = $request->input('search');

            // Split search query into words and expand synonyms
            $searchWords = SearchSynonymService::normalizeAndExpandQuery($search);

            // Get space-removed version for space-insensitive matching
            $spaceRemovedQuery = SearchSynonymService::getSpaceRemovedQuery($search);

            if (!empty($searchWords) || !empty($spaceRemovedQuery)) {
                $query->where(function ($q) use ($searchWords, $spaceRemovedQuery) {
                    // Word-by-word matching with synonym expansion (existing behavior)
                    if (!empty($searchWords)) {
                        $q->where(function ($wordQ) use ($searchWords) {
                            // For each word (or synonym group), it must appear in at least one of the searchable fields
                            // Note: We use LOWER() for case-insensitive matching across all databases
                            foreach ($searchWords as $wordOrSynonyms) {
                                $wordQ->where(function ($subQ) use ($wordOrSynonyms) {
                                    // Handle both single words and synonym arrays
                                    $words = is_array($wordOrSynonyms) ? $wordOrSynonyms : [$wordOrSynonyms];

                                    // At least one synonym must match (OR logic within synonym group)
                                    foreach ($words as $word) {
                                        $subQ->orWhere(function ($innerQ) use ($word) {
                                            // Search in item fields
                                            $innerQ->whereHas('item', function ($itemQuery) use ($word) {
                                                $itemQuery->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"])
                                                    ->orWhereRaw('LOWER(sku) LIKE ?', ["%{$word}%"])
                                                    ->orWhereHas('vendors', function ($vq) use ($word) {
                                                        $vq->whereRaw('LOWER(item_vendor.vendor_sku) LIKE ?', ["%{$word}%"])
                                                           ->orWhereRaw('LOWER(item_vendor.item_number) LIKE ?', ["%{$word}%"]);
                                                    });
                                            })
                                            // Search in borrower name
                                            ->orWhereHas('user', function ($userQuery) use ($word) {
                                                $userQuery->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"]);
                                            })
                                            // Search in borrowing location name
                                            ->orWhereHas('borrowingLocation', function ($locQuery) use ($word) {
                                                $locQuery->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"]);
                                            })
                                            // Search in checkout notes
                                            ->orWhereRaw('LOWER(notes) LIKE ?', ["%{$word}%"]);
                                        });
                                    }
                                });
                            }
                        });
                    }

                    // Space-insensitive matching (new behavior)
                    // Matches queries like "48in" with database values like "48 inch pipe"
                    if (!empty($spaceRemovedQuery)) {
                        $q->orWhere(function ($spaceQ) use ($spaceRemovedQuery) {
                            // Search in item fields
                            $spaceQ->whereHas('item', function ($itemQuery) use ($spaceRemovedQuery) {
                                $itemNameExpr = SearchSynonymService::getSpaceRemovedFieldExpression('name');
                                $itemSkuExpr = SearchSynonymService::getSpaceRemovedFieldExpression('sku');

                                $itemQuery->whereRaw("{$itemNameExpr} LIKE ?", ["%{$spaceRemovedQuery}%"])
                                    ->orWhereRaw("{$itemSkuExpr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                            })
                            // Search in borrower name
                            ->orWhereHas('user', function ($userQuery) use ($spaceRemovedQuery) {
                                $userNameExpr = SearchSynonymService::getSpaceRemovedFieldExpression('name');
                                $userQuery->whereRaw("{$userNameExpr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                            })
                            // Search in borrowing location name
                            ->orWhereHas('borrowingLocation', function ($locQuery) use ($spaceRemovedQuery) {
                                $locNameExpr = SearchSynonymService::getSpaceRemovedFieldExpression('name');
                                $locQuery->whereRaw("{$locNameExpr} LIKE ?", ["%{$spaceRemovedQuery}%"]);
                            })
                            // Search in checkout notes
                            ->orWhereRaw(SearchSynonymService::getSpaceRemovedFieldExpression('notes') . " LIKE ?", ["%{$spaceRemovedQuery}%"]);
                        });
                    }
                });
            }
        }

        if ($overdueOnly) {
            $query->overdue()->orderBy('expected_return_at');
        } else {
            $query->active()->orderBy('checked_out_at', 'desc');
        }

        $checkouts = $query->paginate(20)->withQueryString();

        // Add authorization info and overdue status for each checkout
        $checkouts->getCollection()->transform(function ($checkout) {
            $checkout->can_checkin = Auth::user()->can('checkin', $checkout);
            $checkout->is_overdue = $checkout->isOverdue();
            $checkout->is_loan_transfer = $checkout->isLoanTransfer();
            $checkout->is_location_loan = $checkout->isLocationLoan();
            return $checkout;
        });

        // Count overdue checkouts for the badge
        $overdueCount = ItemCheckout::whereHas('item', function ($query) use ($location) {
            $query->where('location_id', $location->id);
        })->overdue()->count();

        return Inertia::render('Locations/Checkouts/Index', [
            'location' => $location,
            'checkouts' => $checkouts,
            'overdueOnly' => $overdueOnly,
            'overdueCount' => $overdueCount,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * Check out an item.
     */
    public function checkout(Request $request, Location $location, Item $item)
    {
        Gate::authorize('checkoutItems', $location);

        abort_if($item->location_id !== $location->id, 404);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'expected_return_at' => 'nullable|date|after:now',
            'notes' => 'nullable|string',
            'confirm_overbook' => 'nullable|boolean',
        ]);

        // Check if enough quantity available - warn but allow override
        if ($item->available_quantity < $validated['quantity'] && empty($validated['confirm_overbook'])) {
            $checkedOutQuantity = $item->checked_out_quantity;
            $availableQuantity = $item->available_quantity;
            $shortfall = $validated['quantity'] - $availableQuantity;

            return back()->withErrors([
                'overbook_warning' => "This checkout exceeds available quantity by {$shortfall} items. " .
                    "Quantity on hand: {$item->quantity_on_hand}. " .
                    "Currently checked out: {$checkedOutQuantity}. " .
                    "Available for checkout: {$availableQuantity}. " .
                    "Please confirm you want to proceed.",
            ])->withInput();
        }

        $checkout = $item->checkouts()->create([
            'user_id' => Auth::id(),
            'quantity' => $validated['quantity'],
            'checked_out_at' => now(),
            'expected_return_at' => $validated['expected_return_at'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        // Log checkout in item history
        ItemHistory::log(
            $item,
            'checkout',
            Auth::user(),
            -$validated['quantity'], // Negative because it reduces available quantity
            $validated['notes'] ?? null,
            ['checkout_id' => $checkout->id]
        );

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl=' . urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Item checked out successfully.');
    }

    /**
     * Check in an item.
     */
    public function checkin(Request $request, Location $location, Item $item, ItemCheckout $checkout)
    {
        abort_if($item->location_id !== $location->id, 404);
        abort_if($checkout->item_id !== $item->id, 404);

        // Authorize the checkin action
        Gate::authorize('checkin', $checkout);

        if ($checkout->returned_at !== null) {
            return back()->withErrors([
                'checkout' => 'This item has already been returned.',
            ]);
        }

        $quantityReturned = $checkout->quantity;

        // Check if this is a loan transfer checkout
        if ($checkout->transfer_item_id) {
            // Borrower side (tracking-only) or Lender side (regular checkout)
            return $this->handleLoanTransferReturn($request, $location, $item, $checkout);
        }

        $checkout->markAsReturned();

        // Log checkin in item history
        ItemHistory::log(
            $item,
            'checkin',
            Auth::user(),
            $quantityReturned, // Positive because it increases available quantity
            null,
            ['checkout_id' => $checkout->id]
        );

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl=' . urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Item checked in successfully.');
    }

    /**
     * Handle returning a loan transfer checkout.
     * Works from either side (lender or borrower).
     * - Reduces quantity at borrower location
     * - Marks both checkouts as returned
     * - Updates transfer's actual_return_at
     */
    protected function handleLoanTransferReturn(Request $request, Location $location, Item $item, ItemCheckout $checkout)
    {
        $transferItem = $checkout->transferItem;
        if (!$transferItem) {
            return back()->withErrors(['error' => 'Transfer item not found for this checkout.']);
        }

        $transfer = $transferItem->transfer;
        if (!$transfer) {
            return back()->withErrors(['error' => 'Transfer not found for this checkout.']);
        }

        // Verify transfer is completed and not already returned
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'Transfer must be completed before return.']);
        }

        if ($transfer->actual_return_at) {
            return back()->withErrors(['error' => 'Loan has already been returned.']);
        }

        $quantity = $checkout->quantity;
        $isBorrowerSide = $checkout->isTrackingOnly();

        // Get both checkouts
        $otherCheckout = ItemCheckout::where('transfer_item_id', $transferItem->id)
            ->where('id', '!=', $checkout->id)
            ->whereNull('returned_at')
            ->first();

        // Determine which is borrower (tracking-only) and which is lender
        $borrowerCheckout = $isBorrowerSide ? $checkout : $otherCheckout;
        $lenderCheckout = $isBorrowerSide ? $otherCheckout : $checkout;

        $borrowerItem = $borrowerCheckout?->item;
        $lenderItem = $lenderCheckout?->item;

        DB::beginTransaction();
        try {
            // 1. Reduce quantity_on_hand at borrower (destination) location
            if ($borrowerItem) {
                $borrowerItem->adjustQuantity(-$quantity, 'Loan returned to ' . $transfer->sourceLocation->name);
            }

            // 2. Mark both checkouts as returned
            $checkout->markAsReturned();
            if ($otherCheckout) {
                $otherCheckout->markAsReturned();
            }

            // 3. Update transfer's actual_return_at
            $transfer->update(['actual_return_at' => now()]);

            // 4. Log history for borrower's item
            if ($borrowerItem) {
                ItemHistory::log(
                    $borrowerItem,
                    'checkin',
                    Auth::user(),
                    0, // No available quantity change (tracking-only checkout)
                    "Loan returned to {$transfer->sourceLocation->name} (Transfer #{$transfer->id})",
                    ['checkout_id' => $borrowerCheckout->id, 'transfer_id' => $transfer->id]
                );
            }

            // 5. Log checkin for lender's item
            if ($lenderItem) {
                ItemHistory::log(
                    $lenderItem,
                    'checkin',
                    Auth::user(),
                    $quantity,
                    "Loan returned from {$transfer->destinationLocation->name} (Transfer #{$transfer->id})",
                    ['checkout_id' => $lenderCheckout?->id, 'transfer_id' => $transfer->id]
                );

                // Log loan_returned for the source item
                ItemHistory::log(
                    $lenderItem,
                    'loan_returned',
                    Auth::user(),
                    $quantity,
                    "Loan returned from {$transfer->destinationLocation->name}",
                    ['transfer_id' => $transfer->id]
                );
            }

            DB::commit();

            // Always redirect to show page, preserving returnUrl query parameter
            $showRoute = route('locations.items.show', [$location, $item]);
            if ($request->has('returnUrl')) {
                $showRoute .= '?returnUrl=' . urlencode($request->query('returnUrl'));
            }

            return redirect($showRoute)
                ->with('success', 'Loan returned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to return loan from checkout', ['exception' => $e, 'checkout_id' => $checkout->id]);
            return back()->withErrors(['error' => 'Failed to return loan. Please try again.']);
        }
    }
}

