<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ItemCheckoutController extends Controller
{
    /**
     * Display all active checkouts for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('view', $location);

        $checkouts = ItemCheckout::whereHas('item', function ($query) use ($location) {
            $query->where('location_id', $location->id);
        })
        ->with(['item', 'user'])
        ->active()
        ->orderBy('checked_out_at', 'desc')
        ->paginate(20);

        // Add authorization info for each checkout
        $checkouts->getCollection()->transform(function ($checkout) {
            $checkout->can_checkin = Auth::user()->can('checkin', $checkout);
            return $checkout;
        });

        return Inertia::render('Locations/Checkouts/Index', [
            'location' => $location,
            'checkouts' => $checkouts,
        ]);
    }

    /**
     * Display overdue checkouts for a location.
     */
    public function overdue(Location $location): Response
    {
        Gate::authorize('view', $location);

        $checkouts = ItemCheckout::whereHas('item', function ($query) use ($location) {
            $query->where('location_id', $location->id);
        })
        ->with(['item', 'user'])
        ->overdue()
        ->orderBy('expected_return_at')
        ->paginate(20);

        // Add authorization info for each checkout
        $checkouts->getCollection()->transform(function ($checkout) {
            $checkout->can_checkin = Auth::user()->can('checkin', $checkout);
            return $checkout;
        });

        return Inertia::render('Locations/Checkouts/Overdue', [
            'location' => $location,
            'checkouts' => $checkouts,
        ]);
    }

    /**
     * Check out an item.
     */
    public function checkout(Request $request, Location $location, Item $item)
    {
        Gate::authorize('view', $location);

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

        return redirect()->route('locations.items.show', [$location, $item])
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

        return redirect()->route('locations.items.show', [$location, $item])
            ->with('success', 'Item checked in successfully.');
    }
}

