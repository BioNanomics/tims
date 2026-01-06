<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VendorContactController extends Controller
{
    /**
     * Store a new vendor contact for a location.
     * Requires inventory_manager+ role to manage private vendor data.
     */
    public function store(Request $request, Location $location, Vendor $vendor)
    {
        Gate::authorize('viewVendorPrivateData', $location);

        // Use validation rules from VendorContact model
        $validated = $request->validate(VendorContact::validationRules());

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            ...$validated,
        ]);

        return back()->with('success', 'Vendor contact created successfully.');
    }

    /**
     * Update a vendor contact.
     * Requires inventory_manager+ role to manage private vendor data.
     */
    public function update(Request $request, Location $location, Vendor $vendor, VendorContact $contact)
    {
        Gate::authorize('viewVendorPrivateData', $location);

        // Ensure the contact belongs to this location and vendor
        abort_if($contact->location_id !== $location->id || $contact->vendor_id !== $vendor->id, 404);

        // Use validation rules from VendorContact model
        $validated = $request->validate(VendorContact::validationRules());

        $contact->update($validated);

        return back()->with('success', 'Vendor contact updated successfully.');
    }

    /**
     * Delete a vendor contact.
     * Requires inventory_manager+ role to manage private vendor data.
     */
    public function destroy(Location $location, Vendor $vendor, VendorContact $contact)
    {
        Gate::authorize('viewVendorPrivateData', $location);

        // Ensure the contact belongs to this location and vendor
        abort_if($contact->location_id !== $location->id || $contact->vendor_id !== $vendor->id, 404);

        $contact->delete();

        return back()->with('success', 'Vendor contact deleted successfully.');
    }
}

