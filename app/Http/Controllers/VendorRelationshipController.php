<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\VendorRelationship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class VendorRelationshipController extends Controller
{
    /**
     * Display a listing of vendor relationships for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('view', $location);

        $relationships = $location->vendorRelationships()
            ->with('vendor')
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('Locations/VendorRelationships/Index', [
            'location' => $location,
            'relationships' => $relationships,
        ]);
    }

    /**
     * Store a newly created vendor relationship.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'account_number' => 'nullable|string|max:255',
            'discount_rate' => 'nullable|numeric|min:0|max:100',
            'payment_terms' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $relationship = $location->vendorRelationships()->create($validated);

        return redirect()->route('locations.vendor-relationships.index', $location)
            ->with('success', 'Vendor relationship created successfully.');
    }

    /**
     * Display the specified vendor relationship.
     */
    public function show(Location $location, VendorRelationship $vendorRelationship): Response
    {
        Gate::authorize('view', $location);

        abort_if($vendorRelationship->location_id !== $location->id, 404);

        $vendorRelationship->load('vendor');

        return Inertia::render('Locations/VendorRelationships/Show', [
            'location' => $location,
            'relationship' => $vendorRelationship,
        ]);
    }

    /**
     * Update the specified vendor relationship.
     */
    public function update(Request $request, Location $location, VendorRelationship $vendorRelationship)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($vendorRelationship->location_id !== $location->id, 404);

        $validated = $request->validate([
            'account_number' => 'nullable|string|max:255',
            'discount_rate' => 'nullable|numeric|min:0|max:100',
            'payment_terms' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $vendorRelationship->update($validated);

        return redirect()->route('locations.vendor-relationships.index', $location)
            ->with('success', 'Vendor relationship updated successfully.');
    }

    /**
     * Remove the specified vendor relationship.
     */
    public function destroy(Location $location, VendorRelationship $vendorRelationship)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($vendorRelationship->location_id !== $location->id, 404);

        $vendorRelationship->delete();

        return redirect()->route('locations.vendor-relationships.index', $location)
            ->with('success', 'Vendor relationship deleted successfully.');
    }
}
