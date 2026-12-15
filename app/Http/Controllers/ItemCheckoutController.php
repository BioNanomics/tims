<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\TransferItem;
use App\Services\ItemStockMoveService;
use App\Services\SearchSynonymService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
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
            SearchSynonymService::applySearch($query, $request->input('search'), ['notes'], [
                'item' => ['name', 'sku'],
                'item.vendors' => ['item_vendor.vendor_sku', 'item_vendor.item_number'],
                'user' => ['name'],
                'borrowingLocation' => ['name'],
            ]);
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
            'storage_location_id' => $item->quantity_split_by_location ? 'required|exists:storage_locations,id' : 'nullable|exists:storage_locations,id',
        ]);

        $storageLocation = null;
        if ($item->quantity_split_by_location) {
            $storageLocation = $item->storageLocations->firstWhere('id', (int) $validated['storage_location_id']);
            if ($storageLocation === null) {
                return back()->withErrors(['storage_location_id' => 'This item is not tagged at the selected storage location.'])->withInput();
            }

            // Stock on a robot is deployed: it's on hand but not available to check out.
            // Move it off the robot first.
            if ($storageLocation->isRobot()) {
                return back()->withErrors(['storage_location_id' => "Stock on {$storageLocation->path} is deployed on a robot and can't be checked out. Move it to a storage location first."])->withInput();
            }
        }

        // Check if enough quantity available - warn but allow override. For a location, also
        // respect the item-wide figure: pending transfer lines with no "Take from" location
        // are reserved only item-wide.
        $availableQuantity = $storageLocation
            ? min($item->availableQuantityAt($storageLocation), $item->available_quantity)
            : $item->available_quantity;

        if ($availableQuantity < $validated['quantity'] && empty($validated['confirm_overbook'])) {
            $checkedOutQuantity = $storageLocation ? $item->checkedOutQuantityAt($storageLocation) : $item->checked_out_quantity;
            $shortfall = $validated['quantity'] - $availableQuantity;
            $locationNote = $storageLocation ? " at {$storageLocation->path}" : '';

            return back()->withErrors([
                'overbook_warning' => "This checkout exceeds available quantity{$locationNote} by {$shortfall} items. ".
                    "Quantity on hand: {$item->quantity_on_hand}. ".
                    "Currently checked out{$locationNote}: {$checkedOutQuantity}. ".
                    "Available for checkout{$locationNote}: {$availableQuantity}. ".
                    'Please confirm you want to proceed.',
            ])->withInput();
        }

        $checkout = $item->checkouts()->create([
            'user_id' => Auth::id(),
            'storage_location_id' => $storageLocation?->id,
            'quantity' => $validated['quantity'],
            'checked_out_at' => now(),
            'expected_return_at' => $validated['expected_return_at'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        // Checking stock out of a location can take it below that location's threshold.
        $item->queueLowStockCheck();

        // Log checkout in item history
        ItemHistory::log(
            $item,
            'checkout',
            Auth::user(),
            -$validated['quantity'], // Negative because it reduces available quantity
            $validated['notes'] ?? null,
            ['checkout_id' => $checkout->id, 'storage_location_id' => $storageLocation?->id]
        );

        // Always redirect to show page, preserving returnUrl query parameter
        $showRoute = route('locations.items.show', [$location, $item]);
        if ($request->has('returnUrl')) {
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Item checked out successfully.');
    }

    /**
     * Check in an item.
     */
    public function checkin(Request $request, Location $location, Item $item, ItemCheckout $checkout, ItemStockMoveService $moveService)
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

        $validated = $request->validate([
            'return_storage_location_id' => 'nullable|exists:storage_locations,id',
        ]);

        // One transaction: if the move to a different return location fails, the checkout
        // stays open so the user can fix the problem and retry.
        DB::transaction(function () use ($checkout, $item, $location, $validated, $quantityReturned, $moveService) {
            $checkout->markAsReturned();

            // If the item is split by location and it's being returned somewhere other than where
            // it was checked out from, move the quantity there (the single move mechanism used by
            // the explicit "Move Quantity" action).
            if ($item->quantity_split_by_location && $checkout->storage_location_id && ! empty($validated['return_storage_location_id'])) {
                $returnStorageLocationId = (int) $validated['return_storage_location_id'];

                if ($returnStorageLocationId !== $checkout->storage_location_id) {
                    $from = StorageLocation::where('id', $checkout->storage_location_id)->where('location_id', $location->id)->first();
                    $to = StorageLocation::where('id', $returnStorageLocationId)->where('location_id', $location->id)->first();

                    if ($from === null || $to === null) {
                        throw ValidationException::withMessages([
                            'return_storage_location_id' => 'Choose one of your storage locations to return it to.',
                        ]);
                    }

                    $moveService->moveQuantity($item, $from, $to, $quantityReturned, Auth::user(), 'Returned to different location at check-in');
                }
            }
        });

        // A return can end a location's low-stock episode (re-arming its alert).
        $item->queueLowStockCheck();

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
            $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
        }

        return redirect($showRoute)
            ->with('success', 'Item checked in successfully.');
    }

    /**
     * Handle returning a loan transfer checkout.
     * Works from either side (lender or borrower).
     * - Reduces quantity at borrower location
     * - Marks both checkouts as returned
     * - Sets actual_return_at on the loan line (transfer item)
     */
    protected function handleLoanTransferReturn(Request $request, Location $location, Item $item, ItemCheckout $checkout)
    {
        $transferItem = $checkout->transferItem;
        if (! $transferItem) {
            return back()->withErrors(['error' => 'Transfer item not found for this checkout.']);
        }

        $transfer = $transferItem->transfer;
        if (! $transfer) {
            return back()->withErrors(['error' => 'Transfer not found for this checkout.']);
        }

        // Verify transfer is completed and not already returned
        if ($transfer->status !== 'completed') {
            return back()->withErrors(['error' => 'Transfer must be completed before return.']);
        }

        if ($transferItem->actual_return_at) {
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
            // Re-check under a row lock so a concurrent return of this loan line
            // (from here or the transfer page) can't remove stock twice.
            $lockedTransferItem = TransferItem::whereKey($transferItem->id)->lockForUpdate()->first();
            if ($lockedTransferItem->actual_return_at) {
                DB::rollBack();

                return back()->withErrors(['error' => 'Loan has already been returned.']);
            }

            // 1. Reduce quantity_on_hand at borrower (destination) location. For an item split by
            // storage location, take it from the location the loan was received into if known;
            // otherwise adjustQuantity() takes it from the item's spare locations.
            if ($borrowerItem) {
                $returnReason = 'Loan returned to '.$transfer->sourceLocation->name;
                if ($borrowerItem->quantity_split_by_location && $borrowerCheckout->storageLocation) {
                    $borrowerItem->adjustLocationQuantity($borrowerCheckout->storageLocation, -$quantity, $returnReason);
                } else {
                    $borrowerItem->adjustQuantity(-$quantity, $returnReason);
                }
            }

            // 2. Mark both checkouts as returned
            $checkout->markAsReturned();
            if ($otherCheckout) {
                $otherCheckout->markAsReturned();
            }

            // 3. Mark this loan line as returned
            $lockedTransferItem->update(['actual_return_at' => now()]);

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
                $showRoute .= '?returnUrl='.urlencode($request->query('returnUrl'));
            }

            return redirect($showRoute)
                ->with('success', 'Loan returned successfully.');
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to return loan from checkout', ['exception' => $e, 'checkout_id' => $checkout->id]);

            return back()->withErrors(['error' => 'Failed to return loan. Please try again.']);
        }
    }
}
