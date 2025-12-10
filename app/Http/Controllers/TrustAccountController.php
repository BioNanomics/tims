<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrustAccountController extends Controller
{
    /**
     * Display trust accounts for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('view', $location);

        $trustAccounts = $location->trustAccounts()
            ->with(['trustedLocation', 'transactions' => function ($query) {
                $query->latest()->limit(5);
            }])
            ->get();

        return Inertia::render('Locations/Trust/Accounts', [
            'location' => $location,
            'trustAccounts' => $trustAccounts,
        ]);
    }

    /**
     * Display a specific trust account with full transaction history.
     */
    public function show(Location $location, Location $trustedLocation): Response
    {
        Gate::authorize('view', $location);

        $trustAccount = TrustAccount::where('location_id', $location->id)
            ->where('trusted_location_id', $trustedLocation->id)
            ->with(['trustedLocation', 'transactions.performedBy'])
            ->firstOrFail();

        $transactions = $trustAccount->transactions()
            ->with('performedBy')
            ->latest()
            ->paginate(20);

        return Inertia::render('Locations/Trust/AccountDetail', [
            'location' => $location,
            'trustAccount' => $trustAccount,
            'transactions' => $transactions,
        ]);
    }

    /**
     * Credit a trust account.
     */
    public function credit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:500',
        ]);

        $trustAccount = TrustAccount::where('location_id', $location->id)
            ->where('trusted_location_id', $trustedLocation->id)
            ->firstOrFail();

        $trustAccount->credit(
            $validated['amount'],
            $request->user(),
            $validated['description'] ?? null
        );

        return back()->with('success', 'Trust account credited successfully.');
    }

    /**
     * Debit a trust account.
     */
    public function debit(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:500',
        ]);

        $trustAccount = TrustAccount::where('location_id', $location->id)
            ->where('trusted_location_id', $trustedLocation->id)
            ->firstOrFail();

        $trustAccount->debit(
            $validated['amount'],
            $request->user(),
            $validated['description'] ?? null
        );

        return back()->with('success', 'Trust account debited successfully.');
    }

    /**
     * Update trust account settings.
     */
    public function update(Request $request, Location $location, Location $trustedLocation): RedirectResponse
    {
        Gate::authorize('manageAccessRequests', $location);

        $validated = $request->validate([
            'emergency_override' => 'required|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        $trustAccount = TrustAccount::where('location_id', $location->id)
            ->where('trusted_location_id', $trustedLocation->id)
            ->firstOrFail();

        $trustAccount->update($validated);

        return back()->with('success', 'Trust account settings updated successfully.');
    }
}
