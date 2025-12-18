<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Vendor;
use App\Models\LocationVendorNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocationVendorNoteController extends Controller
{
    /**
     * Store or update a location's note for a vendor.
     */
    public function store(Request $request, Location $location, Vendor $vendor)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        LocationVendorNote::updateOrCreate(
            [
                'location_id' => $location->id,
                'vendor_id' => $vendor->id,
            ],
            $validated
        );

        return back()->with('success', 'Vendor note updated successfully.');
    }

    /**
     * Delete a location's note for a vendor.
     */
    public function destroy(Location $location, Vendor $vendor)
    {
        Gate::authorize('manageInventory', $location);

        LocationVendorNote::where('location_id', $location->id)
            ->where('vendor_id', $vendor->id)
            ->delete();

        return back()->with('success', 'Vendor note deleted successfully.');
    }
}

