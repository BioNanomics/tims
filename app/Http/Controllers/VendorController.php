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
     * Display a listing of global vendors.
     */
    public function index(): Response
    {
        $vendors = Vendor::global()
            ->with('createdBy')
            ->orderBy('name')
            ->get();

        return Inertia::render('Vendors/Index', [
            'vendors' => $vendors,
        ]);
    }

    /**
     * Display vendors accessible to a location.
     */
    public function forLocation(Location $location): Response
    {
        Gate::authorize('view', $location);

        $vendors = Vendor::forLocation($location->id)
            ->with('createdBy', 'location')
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
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|url|max:255',
            'is_global' => 'boolean',
            'location_id' => 'nullable|exists:locations,id',
        ]);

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
            return redirect()->route('vendors.index')
                ->with('success', 'Global vendor created successfully.');
        } else {
            return redirect()->route('locations.vendors.index', $vendor->location_id)
                ->with('success', 'Local vendor created successfully.');
        }
    }

    /**
     * Display the specified vendor.
     */
    public function show(Vendor $vendor): Response
    {
        $vendor->load('createdBy', 'location');

        // Get items from this vendor with their locations (using the many-to-many relationship)
        $items = $vendor->items()
            ->with('location')
            ->orderBy('name')
            ->get();

        return Inertia::render('Vendors/Show', [
            'vendor' => $vendor,
            'items' => $items,
        ]);
    }

    /**
     * Show the form for editing the specified vendor.
     */
    public function edit(Vendor $vendor): Response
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

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|url|max:255',
        ]);

        $vendor->update($validated);

        if ($vendor->is_global) {
            return redirect()->route('vendors.index')
                ->with('success', 'Vendor updated successfully.');
        } else {
            return redirect()->route('locations.vendors.index', $vendor->location_id)
                ->with('success', 'Vendor updated successfully.');
        }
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
            return redirect()->route('vendors.index')
                ->with('success', 'Vendor deleted successfully.');
        } else {
            return redirect()->route('locations.vendors.index', $locationId)
                ->with('success', 'Vendor deleted successfully.');
        }
    }
}
