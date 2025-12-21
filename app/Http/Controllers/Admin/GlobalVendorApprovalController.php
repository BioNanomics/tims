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
     * Display a list of pending global vendor approval requests.
     */
    public function index(): Response
    {
        $pendingRequests = Vendor::pendingGlobalApproval()
            ->with(['createdBy', 'location'])
            ->orderBy('global_approval_requested_at', 'asc')
            ->get();

        return Inertia::render('Admin/GlobalVendorRequests/Index', [
            'pendingRequests' => $pendingRequests,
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
}

