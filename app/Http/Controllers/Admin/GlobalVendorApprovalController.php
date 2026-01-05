<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Notifications\GlobalVendorApprovedNotification;
use App\Notifications\GlobalVendorRejectedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class GlobalVendorApprovalController extends Controller
{
    /**
     * Display a list of pending global vendor approval requests and existing global vendors.
     */
    public function index(): Response
    {
        $pendingRequests = Vendor::pendingGlobalApproval()
            ->with(['createdBy', 'location'])
            ->orderBy('global_approval_requested_at', 'asc')
            ->get();

        $globalVendors = Vendor::global()
            ->with(['createdBy'])
            ->orderBy('name')
            ->get();

        return Inertia::render('Admin/GlobalVendorRequests/Index', [
            'pendingRequests' => $pendingRequests,
            'globalVendors' => $globalVendors,
        ]);
    }

    /**
     * Approve a global vendor request.
     */
    public function approve(Request $request, Vendor $vendor)
    {
        // Verify the vendor has a pending request
        if (!$vendor->hasPendingGlobalApproval()) {
            return back()->with('error', 'This vendor does not have a pending global approval request.');
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        // Get the requesting user before we modify the vendor
        $requestingUser = $vendor->createdBy;

        // Approve the request
        $vendor->approveGlobalStatus(Auth::user(), $validated['notes'] ?? null);

        // Notify the requesting user
        if ($requestingUser) {
            $requestingUser->notify(new GlobalVendorApprovedNotification($vendor));
        }

        return redirect()->route('admin.global-vendor-requests.index')
            ->with('success', "Vendor \"{$vendor->name}\" has been approved as a global vendor.");
    }

    /**
     * Reject a global vendor request.
     */
    public function reject(Request $request, Vendor $vendor)
    {
        // Verify the vendor has a pending request
        if (!$vendor->hasPendingGlobalApproval()) {
            return back()->with('error', 'This vendor does not have a pending global approval request.');
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        // Get the requesting user before we modify the vendor
        $requestingUser = $vendor->createdBy;

        // Reject the request
        $vendor->rejectGlobalStatus(Auth::user(), $validated['notes'] ?? null);

        // Notify the requesting user
        if ($requestingUser) {
            $requestingUser->notify(new GlobalVendorRejectedNotification($vendor));
        }

        return redirect()->route('admin.global-vendor-requests.index')
            ->with('success', "Global vendor request for \"{$vendor->name}\" has been rejected.");
    }

    /**
     * Update a global vendor's details.
     */
    public function update(Request $request, Vendor $vendor)
    {
        // Verify the vendor is global
        if (!$vendor->isGlobal()) {
            return back()->with('error', 'This vendor is not a global vendor.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'website' => 'nullable|url|max:255',
            'customer_service_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'customer_service_phone' => [
                'nullable',
                'string',
                'max:255',
            ],
            'sales_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'sales_phone' => [
                'nullable',
                'string',
                'max:255',
            ],
            'url_product_pattern' => [
                'nullable',
                'string',
                'max:500',
                function ($attribute, $value, $fail) {
                    if ($value === null || $value === '') {
                        return;
                    }
                    // Use # as delimiter to avoid conflicts with forward slashes in the pattern
                    set_error_handler(function () {
                    });
                    $result = @preg_match('#' . $value . '#', '');
                    restore_error_handler();
                    if ($result === false) {
                        $fail('The URL product pattern must be a valid regular expression.');
                    }
                },
            ],
        ]);

        $vendor->update($validated);

        return redirect()->route('admin.global-vendor-requests.index')
            ->with('success', "Global vendor \"{$vendor->name}\" has been updated.");
    }

    /**
     * Revoke global status from a vendor, converting it back to a local vendor.
     */
    public function revokeGlobalStatus(Vendor $vendor)
    {
        // Verify the vendor is global
        if (!$vendor->isGlobal()) {
            return back()->with('error', 'This vendor is not a global vendor.');
        }

        // Find a location that has items tied to this vendor
        $locationWithItems = $vendor->items()
            ->with('location')
            ->first()
            ?->location;

        if (!$locationWithItems) {
            return back()->with('error', 'Cannot revoke global status: No location has items tied to this vendor. Please delete the vendor instead.');
        }

        // Convert to local vendor for the location that has items
        $vendor->update([
            'is_global' => false,
            'location_id' => $locationWithItems->id,
            'global_approval_status' => null,
            'global_approval_requested_at' => null,
            'global_approval_reviewed_by' => null,
            'global_approval_reviewed_at' => null,
            'global_approval_notes' => null,
        ]);

        return redirect()->route('admin.global-vendor-requests.index')
            ->with('success', "Global status revoked for \"{$vendor->name}\". It is now a local vendor for {$locationWithItems->name}.");
    }
}

