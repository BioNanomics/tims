<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\GlobalVendorRequestNotification;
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
            'canCreateVendor' => Gate::allows('createVendor', $location),
        ]);
    }

    /**
     * Show the form for creating a new vendor.
     */
    public function create(Request $request): Response
    {
        $locationId = $request->query('location_id') ? (int) $request->query('location_id') : null;
        $location = null;

        // If coming from a location context, load and verify access
        if ($locationId) {
            $location = Location::findOrFail($locationId);
            Gate::authorize('createVendor', $location);
        }

        return Inertia::render('Vendors/Create', [
            'location' => $location,
            'isSystemAdmin' => Auth::user()->isAdmin(),
        ]);
    }

    /**
     * Store a newly created vendor (quick inline creation for AJAX requests).
     * Returns JSON response for use in modals/inline forms.
     */
    public function storeQuick(Request $request, Location $location)
    {
        Gate::authorize('createVendor', $location);

        // Use validation rules from Vendor model
        $validated = $request->validate(Vendor::validationRules());

        $isSystemAdmin = Auth::user()->isAdmin();
        $requestsGlobalStatus = $validated['is_global'] ?? false;

        // Check for duplicate global vendor (case-insensitive)
        $existingGlobalVendor = Vendor::global()
            ->whereRaw('LOWER(name) = ?', [strtolower($validated['name'])])
            ->first();

        if ($existingGlobalVendor) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => [
                    'name' => ["A global vendor named \"{$existingGlobalVendor->name}\" already exists. Please use the existing global vendor instead of creating a duplicate."],
                ],
            ], 422);
        }

        // System admin creating a global vendor directly
        if ($requestsGlobalStatus && $isSystemAdmin) {
            $validated['location_id'] = null;
            // No approval needed for system admins
        }
        // Non-admin requesting global status - create as local with pending approval
        elseif ($requestsGlobalStatus && !$isSystemAdmin) {
            // Override is_global to false - it stays local until approved
            $validated['is_global'] = false;
            $validated['global_approval_status'] = 'pending';
            $validated['global_approval_requested_at'] = now();
            $validated['location_id'] = $location->id;
        }
        // Creating a local vendor (no global status requested)
        else {
            $validated['is_global'] = false;
            $validated['location_id'] = $location->id;

            // Check for duplicate local vendor at the same location (case-insensitive)
            $existingLocalVendor = Vendor::where('location_id', $location->id)
                ->where('is_global', false)
                ->whereRaw('LOWER(name) = ?', [strtolower($validated['name'])])
                ->first();

            if ($existingLocalVendor) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => [
                        'name' => ["A vendor named \"{$existingLocalVendor->name}\" already exists at this location. Please use the existing vendor instead of creating a duplicate."],
                    ],
                ], 422);
            }
        }

        $vendor = Vendor::create([
            ...$validated,
            'created_by_user_id' => Auth::id(),
        ]);

        // If this is a global approval request, notify system admins
        if ($vendor->hasPendingGlobalApproval()) {
            $systemAdmins = User::where('is_admin', true)->get();
            foreach ($systemAdmins as $admin) {
                $admin->notify(new GlobalVendorRequestNotification($vendor));
            }
        }

        // Return the created vendor as JSON
        return response()->json([
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'is_global' => $vendor->is_global,
                'website' => $vendor->website,
                'customer_service_email' => $vendor->customer_service_email,
                'customer_service_phone' => $vendor->customer_service_phone,
            ],
            'message' => $vendor->hasPendingGlobalApproval()
                ? 'Vendor created. Your request for global vendor status has been submitted for review.'
                : 'Vendor created successfully.',
        ], 201);
    }

    /**
     * Store a newly created vendor.
     */
    public function store(Request $request)
    {
        // Use validation rules from Vendor model
        $validated = $request->validate(Vendor::validationRules());

        $isSystemAdmin = Auth::user()->isAdmin();
        $requestsGlobalStatus = $validated['is_global'] ?? false;

        // Always require a location_id for non-system-admin users
        if (!$isSystemAdmin && !isset($validated['location_id'])) {
            return back()->withErrors(['location_id' => 'Location is required.']);
        }

        // Check for duplicate global vendor (case-insensitive)
        $existingGlobalVendor = Vendor::global()
            ->whereRaw('LOWER(name) = ?', [strtolower($validated['name'])])
            ->first();

        if ($existingGlobalVendor) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => "A global vendor named \"{$existingGlobalVendor->name}\" already exists. Please use the existing global vendor instead of creating a duplicate.",
                ])
                ->with('existing_vendor_id', $existingGlobalVendor->id);
        }

        // System admin creating a global vendor directly
        if ($requestsGlobalStatus && $isSystemAdmin) {
            $validated['location_id'] = null;
            // No approval needed for system admins
        }
        // Non-admin requesting global status - create as local with pending approval
        elseif ($requestsGlobalStatus && !$isSystemAdmin) {
            $location = Location::findOrFail($validated['location_id']);
            Gate::authorize('createVendor', $location);

            // Override is_global to false - it stays local until approved
            $validated['is_global'] = false;
            $validated['global_approval_status'] = 'pending';
            $validated['global_approval_requested_at'] = now();
        }
        // Creating a local vendor (no global status requested)
        else {
            $location = Location::findOrFail($validated['location_id']);
            Gate::authorize('createVendor', $location);

            // Check for duplicate local vendor at the same location (case-insensitive)
            $existingLocalVendor = Vendor::where('location_id', $validated['location_id'])
                ->where('is_global', false)
                ->whereRaw('LOWER(name) = ?', [strtolower($validated['name'])])
                ->first();

            if ($existingLocalVendor) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'name' => "A vendor named \"{$existingLocalVendor->name}\" already exists at this location. Please use the existing vendor instead of creating a duplicate.",
                    ])
                    ->with('existing_vendor_id', $existingLocalVendor->id);
            }
        }

        $vendor = Vendor::create([
            ...$validated,
            'created_by_user_id' => Auth::id(),
        ]);

        // If this is a global approval request, notify system admins
        if ($vendor->hasPendingGlobalApproval()) {
            $systemAdmins = User::where('is_admin', true)->get();
            foreach ($systemAdmins as $admin) {
                $admin->notify(new GlobalVendorRequestNotification($vendor));
            }

            return redirect()->route('locations.vendors.index', $vendor->location_id)
                ->with('success', 'Vendor created. Your request for global vendor status has been submitted for review.');
        }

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

        Item::precomputeOnOrderQuantities($items);

        // If viewing from a location context, check authorization for private data
        $locationId = $request->query('location_id') ? (int) $request->query('location_id') : null;
        $locationNote = null;
        $locationContacts = [];
        $canViewPrivateData = false;

        if ($locationId) {
            $location = Location::findOrFail($locationId);

            // Check if user can view private vendor data (contacts and notes)
            $canViewPrivateData = Gate::check('viewVendorPrivateData', $location);

            // Only load private data if authorized
            if ($canViewPrivateData) {
                $locationNote = $vendor->noteForLocation($locationId);
                $locationContacts = $vendor->contactsForLocation($locationId);
            }
        }

        // Determine if user can edit this vendor
        $canEdit = false;
        if ($vendor->is_global) {
            // Only system admins can edit global vendors
            $canEdit = Auth::user()->isAdmin();
        } else {
            // For local vendors, check if user has manageInventory permission for the vendor's location
            $canEdit = Gate::check('manageInventory', $vendor->location);
        }

        return Inertia::render('Vendors/Show', [
            'vendor' => $vendor,
            'items' => $items,
            'locationNote' => $locationNote,
            'locationContacts' => $locationContacts,
            'locationId' => $locationId,
            'can' => [
                'edit' => $canEdit,
                'viewPrivateData' => $canViewPrivateData,
            ],
        ]);
    }

    /**
     * Show the form for editing the specified vendor.
     */
    public function edit(Request $request, Vendor $vendor): Response
    {
        // Authorization: global vendors can only be edited by system admins, local vendors by location admins
        if ($vendor->is_global) {
            abort_unless(Auth::user()->isAdmin(), 403, 'Only system admins can edit global vendors.');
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
        // Authorization: global vendors can only be edited by system admins, local vendors by location admins
        if ($vendor->is_global) {
            abort_unless(Auth::user()->isAdmin(), 403, 'Only system admins can edit global vendors.');
        } else {
            Gate::authorize('manageInventory', $vendor->location);
        }

        $isSystemAdmin = Auth::user()->isAdmin();

        // Use validation rules from Vendor model (location_id is not directly editable here)
        $rules = Vendor::validationRules();
        unset($rules['location_id']);

        $validated = $request->validate($rules);

        $requestsGlobalStatus = $validated['is_global'] ?? false;
        $isPromotionRequest = $requestsGlobalStatus && !$vendor->is_global;

        if ($isPromotionRequest) {
            // Check for duplicate global vendor (case-insensitive)
            $existingGlobalVendor = Vendor::global()
                ->whereRaw('LOWER(name) = ?', [strtolower($validated['name'])])
                ->first();

            if ($existingGlobalVendor) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'name' => "A global vendor named \"{$existingGlobalVendor->name}\" already exists. Please use the existing global vendor instead of creating a duplicate.",
                    ]);
            }

            if ($isSystemAdmin) {
                // System admins can promote a vendor to global directly, no approval needed
                $validated['location_id'] = null;
            } else {
                // Non-admins submit a request for review; the vendor stays local until an admin approves it
                unset($validated['is_global']);

                $vendor->update(array_merge($validated, [
                    'global_approval_status' => 'pending',
                    'global_approval_requested_at' => now(),
                ]));

                $systemAdmins = User::where('is_admin', true)->get();
                foreach ($systemAdmins as $admin) {
                    $admin->notify(new GlobalVendorRequestNotification($vendor));
                }

                $redirectParams = ['vendor' => $vendor->id];
                if ($request->query('location_id')) {
                    $redirectParams['location_id'] = $request->query('location_id');
                }

                return redirect()->route('vendors.show', $redirectParams)
                    ->with('success', 'Vendor updated. Your request for global vendor status has been submitted for review.');
            }
        } else {
            // Not a promotion to global: is_global can't be changed through this form
            unset($validated['is_global']);
        }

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
        // Authorization: global vendors can only be deleted by system admins, local vendors by location admins
        if ($vendor->is_global) {
            abort_unless(Auth::user()->isAdmin(), 403, 'Only system admins can delete global vendors.');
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
