<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocationContactController extends Controller
{
    /**
     * Store a new contact for a location.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('update', $location);

        // Use validation rules from LocationContact model
        $validated = $request->validate(LocationContact::validationRules());

        $contact = LocationContact::create([
            'location_id' => $location->id,
            ...$validated,
        ]);

        return back()->with('success', 'Contact created successfully.');
    }

    /**
     * Update a location contact.
     */
    public function update(Request $request, Location $location, LocationContact $contact)
    {
        Gate::authorize('update', $location);

        // Ensure the contact belongs to this location
        abort_if($contact->location_id !== $location->id, 404);

        // Use validation rules from LocationContact model
        $validated = $request->validate(LocationContact::validationRules());

        $contact->update($validated);

        return back()->with('success', 'Contact updated successfully.');
    }

    /**
     * Delete a location contact.
     */
    public function destroy(Location $location, LocationContact $contact)
    {
        Gate::authorize('update', $location);

        // Ensure the contact belongs to this location
        abort_if($contact->location_id !== $location->id, 404);

        $contact->delete();

        return back()->with('success', 'Contact deleted successfully.');
    }
}

