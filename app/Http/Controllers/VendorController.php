<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class VendorController extends Controller
{
    /**
     * Redirect to dashboard (global vendors page removed).
     */
    public function index()
    {
        return redirect()->route('dashboard')
            ->with('info', 'Vendor management is now location-specific. Please select a location to view vendors.');
    }

    /**
     * Display vendors accessible to a location.
     */
    public function forLocation(Location $location): Response
    {
        Gate::authorize('view', $location);

        $vendors = Vendor::forLocation($location->id)
            ->with('createdBy', 'location')
            ->withCount(['items' => function ($query) use ($location) {
                $query->where('items.location_id', $location->id);
            }])
            ->orderBy('is_global', 'desc')
            ->orderBy('name')
            ->get();

        return Inertia::render('Locations/Vendors/Index', [
            'location' => $location,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Show the form for creating a new vendor.
     */
    public function create(): Response
    {
        return Inertia::render('Vendors/Create');
    }

    /**
     * Store a newly created vendor.
     */
    public function store(Request $request)
    {
        // Use validation rules from Vendor model
        $validated = $request->validate(Vendor::validationRules());

        // If creating a global vendor, user must be admin of at least one location
        if ($validated['is_global'] ?? false) {
            $hasAdminRole = Auth::user()->locations()
                ->wherePivotIn('role', ['owner', 'co_owner', 'admin'])
                ->exists();

            if (!$hasAdminRole) {
                return back()->withErrors(['is_global' => 'Only location admins can create global vendors.']);
            }

            $validated['location_id'] = null;
        } else {
            // For local vendors, verify user has admin access to the location
            if (!isset($validated['location_id'])) {
                return back()->withErrors(['location_id' => 'Location is required for local vendors.']);
            }

            $location = Location::findOrFail($validated['location_id']);
            Gate::authorize('manageInventory', $location);
        }

        $vendor = Vendor::create([
            ...$validated,
            'created_by_user_id' => Auth::id(),
        ]);

        if ($vendor->is_global) {
            return redirect()->route('dashboard')
                ->with('success', 'Global vendor created successfully.');
        } else {
            return redirect()->route('locations.vendors.index', $vendor->location_id)
                ->with('success', 'Local vendor created successfully.');
        }
    }

    /**
     * Display the specified vendor.
     */
    public function show(Request $request, Vendor $vendor): Response
    {
        $vendor->load('createdBy', 'location');

        // Get items from this vendor with their locations (using the many-to-many relationship)
        $items = $vendor->items()
            ->with('location')
            ->orderBy('name')
            ->get();

        // If viewing from a location context, load location-specific data
        $locationId = $request->query('location_id') ? (int) $request->query('location_id') : null;
        $locationNote = null;
        $locationContacts = [];

        if ($locationId) {
            $locationNote = $vendor->noteForLocation($locationId);
            $locationContacts = $vendor->contactsForLocation($locationId);
        }

        return Inertia::render('Vendors/Show', [
            'vendor' => $vendor,
            'items' => $items,
            'locationNote' => $locationNote,
            'locationContacts' => $locationContacts,
            'locationId' => $locationId,
        ]);
    }

    /**
     * Show the form for editing the specified vendor.
     */
    public function edit(Request $request, Vendor $vendor): Response
    {
        // Authorization: global vendors can be edited by any admin, local vendors only by location admins
        if ($vendor->is_global) {
            $hasAdminRole = Auth::user()->locations()
                ->wherePivotIn('role', ['owner', 'co_owner', 'admin'])
                ->exists();
            abort_unless($hasAdminRole, 403, 'Only admins can edit global vendors.');
        } else {
            Gate::authorize('manageInventory', $vendor->location);
        }

        $vendor->load('location');

        return Inertia::render('Vendors/Edit', [
            'vendor' => $vendor,
            'locationId' => $request->query('location_id') ? (int) $request->query('location_id') : null,
        ]);
    }

    /**
     * Update the specified vendor.
     */
    public function update(Request $request, Vendor $vendor)
    {
        // Authorization: global vendors can be edited by any admin, local vendors only by location admins
        if ($vendor->is_global) {
            $hasAdminRole = Auth::user()->locations()
                ->wherePivotIn('role', ['owner', 'co_owner', 'admin'])
                ->exists();

            if (!$hasAdminRole) {
                abort(403, 'Only location admins can edit global vendors.');
            }
        } else {
            Gate::authorize('manageInventory', $vendor->location);
        }

        // Use validation rules from Vendor model (excluding is_global and location_id for updates)
        $rules = Vendor::validationRules();
        unset($rules['is_global'], $rules['location_id']);

        $validated = $request->validate($rules);

        $vendor->update($validated);

        // Redirect to vendor show page, preserving location_id if present
        $redirectParams = ['vendor' => $vendor->id];
        if ($request->query('location_id')) {
            $redirectParams['location_id'] = $request->query('location_id');
        }

        return redirect()->route('vendors.show', $redirectParams)->with('success', 'Vendor updated successfully.');
    }

    /**
     * Remove the specified vendor.
     */
    public function destroy(Vendor $vendor)
    {
        // Authorization: global vendors can be deleted by any admin, local vendors only by location admins
        if ($vendor->is_global) {
            $hasAdminRole = Auth::user()->locations()
                ->wherePivotIn('role', ['owner', 'co_owner', 'admin'])
                ->exists();

            if (!$hasAdminRole) {
                abort(403, 'Only location admins can delete global vendors.');
            }
        } else {
            Gate::authorize('manageInventory', $vendor->location);
        }

        // TODO: Check if vendor has items (will implement in Phase 6)

        $isGlobal = $vendor->is_global;
        $locationId = $vendor->location_id;

        $vendor->delete();

        if ($isGlobal) {
            return redirect()->route('dashboard')
                ->with('success', 'Vendor deleted successfully.');
        } else {
            return redirect()->route('locations.vendors.index', $locationId)
                ->with('success', 'Vendor deleted successfully.');
        }
    }
}
