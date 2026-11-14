<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TrustRelationshipController extends Controller
{
    /**
     * Display trust relationships for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('viewTrustRelationships', $location);

        // Get all trust relationships (both outgoing and incoming)
        $outgoing = $location->outgoingTrustRequests()
            ->with(['requestedLocation'])
            ->latest()
            ->get();

        $incoming = $location->incomingTrustRequests()
            ->with(['requesterLocation'])
            ->latest()
            ->get();

        // Combine and enrich all relationships
        $allRelationships = $outgoing->concat($incoming)->map(function ($relationship) use ($location) {
            // Determine partner location and direction
            $isOutgoing = $relationship->requester_location_id === $location->id;
            $partnerLocation = $isOutgoing ? $relationship->requestedLocation : $relationship->requesterLocation;

            // Skip relationships where partner location no longer exists
            if (!$partnerLocation) {
                return null;
            }

            // Determine if this location needs to approve
            $awaitingApproval = $relationship->status === 'pending' && !$isOutgoing;

            // Get the relevant date
            $date = $relationship->status === 'approved'
                ? $relationship->responded_at
                : $relationship->requested_at;

            // Count transfers between these locations
            $transferCount = \App\Models\Transfer::where(function ($query) use ($location, $partnerLocation) {
                $query->where('source_location_id', $location->id)
                    ->where('destination_location_id', $partnerLocation->id);
            })->orWhere(function ($query) use ($location, $partnerLocation) {
                $query->where('source_location_id', $partnerLocation->id)
                    ->where('destination_location_id', $location->id);
            })->where('status', 'completed')->count();

            return [
                'id' => $relationship->id,
                'partner_location' => [
                    'id' => $partnerLocation->id,
                    'name' => $partnerLocation->name,
                ],
                'status' => $relationship->status,
                'date' => $date,
                'balance' => $relationship->status === 'approved'
                    ? $relationship->getBalanceForLocation($location->id)
                    : null,
                'transfer_count' => $transferCount,
                'awaiting_approval' => $awaitingApproval,
                'is_outgoing' => $isOutgoing,
            ];
        })->filter()->sortByDesc('date')->values();

        // Get active invitation tokens for this location
        $invitationTokens = $location->trustInvitationTokens()
            ->valid()
            ->with('createdBy:id,name')
            ->latest()
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'token' => $token->token,
                'url' => $token->getInvitationUrl(),
                'expires_at' => $token->expires_at,
                'max_uses' => $token->max_uses,
                'uses_count' => $token->uses_count,
                'created_by' => $token->createdBy?->name,
                'created_at' => $token->created_at,
            ]);

        return Inertia::render('Locations/Trust/Index', [
            'location' => $location,
            'relationships' => $allRelationships,
            'invitationTokens' => $invitationTokens,
            'can' => [
                'manageTrustRelationshipLifecycle' => Gate::allows('manageTrustRelationshipLifecycle', $location),
            ],
        ]);
    }

    /**
     * Display pending trust requests for a location.
     */
    public function pending(Location $location): Response
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        $pendingRequests = $location->incomingTrustRequests()
            ->pending()
            ->with(['requesterLocation'])
            ->latest()
            ->get()
            ->filter(fn ($request) => $request->requesterLocation !== null)
            ->values();

        return Inertia::render('Locations/Trust/Requests', [
            'location' => $location,
            'pendingRequests' => $pendingRequests,
            'can' => [
                'manageTrustRelationshipLifecycle' => Gate::allows('manageTrustRelationshipLifecycle', $location),
            ],
        ]);
    }

    /**
     * Store a new trust request.
     * Global admins' requests are auto-approved.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        $validated = $request->validate([
            'requested_location_id' => 'required|exists:locations,id',
        ]);

        // Check if trust relationship already exists
        $existing = TrustRelationship::betweenLocations($location->id, $validated['requested_location_id'])->first();

        if ($existing) {
            return back()->with('error', 'A trust relationship already exists with this location.');
        }

        $trustRelationship = TrustRelationship::create([
            'requester_location_id' => $location->id,
            'requested_location_id' => $validated['requested_location_id'],
            'status' => 'pending',
        ]);

        // Log audit entry for trust relationship creation
        $requestedLocation = \App\Models\Location::find($validated['requested_location_id']);
        $trustRelationship->logAudit(
            $request->user(),
            $location,
            "Trust relationship requested. Requester: {$location->name}, Requested: {$requestedLocation->name}"
        );

        // Global admins' trust requests are auto-approved
        if ($request->user()->isAdmin()) {
            $trustRelationship->approve();

            // Log audit entry for auto-approval
            $trustRelationship->logAudit(
                $request->user(),
                $location,
                "Trust relationship auto-approved (system admin). Status: 'pending' → 'approved'"
            );

            return back()->with('success', 'Trust relationship established (auto-approved as system admin).');
        }

        return back()->with('success', 'Trust request sent successfully.');
    }

    /**
     * Approve a trust request with approver's settings.
     */
    public function approve(Request $request, TrustRelationship $trustRelationship): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $trustRelationship->requestedLocation);

        if ($trustRelationship->status !== 'pending') {
            return back()->with('error', 'This trust request has already been processed.');
        }

        $validated = $request->validate([
            'charge_setting' => 'required|in:always,ask,never',
            'allow_inventory_browsing' => 'required|boolean',
        ]);

        $trustRelationship->approve([
            'charge_setting' => $validated['charge_setting'],
            'allow_inventory_browsing' => $validated['allow_inventory_browsing'],
        ]);

        // Log audit entry for approval
        $requesterLocation = $trustRelationship->requesterLocation;
        $requestedLocation = $trustRelationship->requestedLocation;
        $trustRelationship->logAudit(
            $request->user(),
            $requestedLocation,
            "Trust relationship approved. Status: 'pending' → 'approved'. Approver settings - Charge: {$validated['charge_setting']}, Allow Inventory Browsing: " . ($validated['allow_inventory_browsing'] ? 'Yes' : 'No') . ". Partner: {$requesterLocation->name}"
        );

        return back()->with('success', 'Trust request approved successfully.');
    }

    /**
     * Reject a trust request.
     */
    public function reject(Request $request, TrustRelationship $trustRelationship): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $trustRelationship->requestedLocation);

        if ($trustRelationship->status !== 'pending') {
            return back()->with('error', 'This trust request has already been processed.');
        }

        $requesterLocation = $trustRelationship->requesterLocation;
        $requestedLocation = $trustRelationship->requestedLocation;

        $trustRelationship->reject();

        // Log audit entry for rejection
        $trustRelationship->logAudit(
            $request->user(),
            $requestedLocation,
            "Trust relationship rejected. Status: 'pending' → 'rejected'. Partner: {$requesterLocation->name}"
        );

        return back()->with('success', 'Trust request rejected.');
    }

    /**
     * Revoke a trust relationship.
     */
    public function destroy(Request $request, Location $location, TrustRelationship $trustRelationship): RedirectResponse
    {
        Gate::authorize('manageTrustRelationshipLifecycle', $location);

        // Verify the location is part of this trust relationship
        if ($trustRelationship->requester_location_id !== $location->id &&
            $trustRelationship->requested_location_id !== $location->id) {
            abort(403, 'Unauthorized');
        }

        if ($trustRelationship->status !== 'approved') {
            return back()->with('error', 'Only approved trust relationships can be revoked.');
        }

        // Determine partner location
        $partnerLocation = $trustRelationship->requester_location_id === $location->id
            ? $trustRelationship->requestedLocation
            : $trustRelationship->requesterLocation;

        $trustRelationship->revoke($location);

        // Log audit entry for revocation
        $trustRelationship->logAudit(
            $request->user(),
            $location,
            "Trust relationship revoked. Status: 'approved' → 'revoked'. Revoked by: {$location->name}, Partner: {$partnerLocation->name}"
        );

        return back()->with('success', 'Trust relationship revoked successfully.');
    }

    /**
     * Display a specific trust relationship.
     */
    public function show(Location $location, TrustRelationship $trustRelationship): Response
    {
        Gate::authorize('viewTrustRelationships', $location);

        // Verify the location is part of this trust relationship
        if ($trustRelationship->requester_location_id !== $location->id &&
            $trustRelationship->requested_location_id !== $location->id) {
            abort(403, 'Unauthorized');
        }

        // Determine the partner location
        $partnerLocation = $trustRelationship->requester_location_id === $location->id
            ? $trustRelationship->requestedLocation
            : $trustRelationship->requesterLocation;

        // Handle case where partner location no longer exists
        if (!$partnerLocation) {
            abort(404, 'The partner location for this trust relationship no longer exists.');
        }

        // Load partner location contacts that are visible to trusted locations
        $partnerContacts = $partnerLocation->contacts()
            ->where('display_to_trusted', true)
            ->get();

        // Get balance from this location's perspective
        $balance = $trustRelationship->getBalanceForLocation($location->id);
        $chargeSetting = $trustRelationship->getChargeSettingForSender($location->id);
        $allowInventoryBrowsing = $trustRelationship->getAllowInventoryBrowsingForLocation($location->id);

        // Get pending adjustment requests for this relationship
        $pendingIncomingRequests = TrustBalanceAdjustmentRequest::with([
            'requestedByUser',
            'requestedByLocation'
        ])
            ->where('trust_relationship_id', $trustRelationship->id)
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->filter(function ($request) use ($location) {
                $counterparty = $request->getCounterpartyLocation();
                return $counterparty && $counterparty->id === $location->id;
            })
            ->values();

        // Get outgoing requests (initiated by this location)
        $pendingOutgoingRequests = TrustBalanceAdjustmentRequest::with([
            'respondedByUser'
        ])
            ->where('trust_relationship_id', $trustRelationship->id)
            ->where('requested_by_location_id', $location->id)
            ->where('status', 'pending')
            ->latest()
            ->get();

        // Get transaction history (paginated). Ordering by id as well as created_at keeps
        // rows written in the same second in a stable order, so pages never repeat or skip rows.
        // Only the fields the page renders are sent: the partner sees these rows, so full
        // user/location/transfer models would expose emails, contact details and settings.
        $transactions = $trustRelationship->transactions()
            ->with([
                'performedBy' => fn ($query) => $query->withTrashed()->select('id', 'name'),
                'performedByLocation' => fn ($query) => $query->withTrashed()->select('id', 'name'),
            ])
            ->latest()
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        // balance_after is stored from the requester's side, like the relationship balance.
        $viewerIsRequester = $trustRelationship->requester_location_id === $location->id;

        $transactionHistory = [
            'data' => $transactions->getCollection()->map(function ($transaction) use ($viewerIsRequester) {
                $balanceAfter = (float) $transaction->balance_after;
                $balanceAfter = $viewerIsRequester || $balanceAfter == 0 ? $balanceAfter : -$balanceAfter;

                return [
                    'id' => $transaction->id,
                    'amount' => $transaction->amount,
                    'type' => $transaction->type,
                    'description' => $transaction->description,
                    'balance_after' => number_format($balanceAfter, 2, '.', ''),
                    'created_at' => $transaction->created_at?->toIso8601String(),
                    'performed_by' => $transaction->performedBy ? [
                        'id' => $transaction->performedBy->id,
                        'name' => $transaction->performedBy->name,
                    ] : null,
                    'performed_by_location' => $transaction->performedByLocation ? [
                        'id' => $transaction->performedByLocation->id,
                        'name' => $transaction->performedByLocation->name,
                    ] : null,
                    'transfer' => $transaction->transfer_id ? [
                        'id' => $transaction->transfer_id,
                    ] : null,
                ];
            })->values(),
            'current_page' => $transactions->currentPage(),
            'last_page' => $transactions->lastPage(),
            'per_page' => $transactions->perPage(),
            'total' => $transactions->total(),
        ];

        return Inertia::render('Locations/Trust/Show', [
            'location' => $location,
            'trustRelationship' => $trustRelationship,
            'partnerLocation' => [
                'id' => $partnerLocation->id,
                'name' => $partnerLocation->name,
                'description' => $partnerLocation->description,
                'contact_email' => $partnerLocation->contact_email,
                'contact_phone' => $partnerLocation->contact_phone,
            ],
            'partnerContacts' => $partnerContacts,
            'balance' => $balance,
            'chargeSetting' => $chargeSetting,
            'allowInventoryBrowsing' => $allowInventoryBrowsing,
            'pendingIncomingRequests' => $pendingIncomingRequests,
            'pendingOutgoingRequests' => $pendingOutgoingRequests,
            'transactions' => $transactionHistory,
            'can' => [
                'manageTrustRelationshipLifecycle' => Gate::allows('manageTrustRelationshipLifecycle', $location),
                'viewTrustRelationshipSettings' => Gate::allows('viewTrustRelationshipSettings', $location),
                'manageTrustRelationshipSettings' => Gate::allows('manageTrustRelationshipSettings', $location),
            ],
        ]);
    }

    public function exportCsv(Location $location, TrustRelationship $trustRelationship): StreamedResponse
    {
        Gate::authorize('viewTrustRelationships', $location);

        if ($trustRelationship->requester_location_id !== $location->id &&
            $trustRelationship->requested_location_id !== $location->id) {
            abort(403, 'Unauthorized');
        }

        $transactions = $trustRelationship->transactions()
            ->with([
                'transfer.transferItems.sourceItem.categories',
                'transfer.transferItems.destinationItem.categories',
                'performedBy',
                'performedByLocation',
            ])
            ->oldest()
            ->get();

        // Prefix values that start with formula-trigger characters to prevent CSV injection.
        $safe = static function (string $value): string {
            return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
        };

        $writer = Writer::createFromString();
        $writer->setOutputBOM(Writer::BOM_UTF8);
        $writer->insertOne([
            'Transaction ID', 'Date', 'Type', 'Item Name', 'Quantity', 'Unit Price',
            'Charge Amount', 'Source Item Categories', 'Receiver Item Categories',
            'Performed By', 'Performed By Location',
        ]);

        foreach ($transactions as $transaction) {
            if ($transaction->isTransferCharge() && $transaction->transfer) {
                $items = $transaction->transfer->transferItems;
                foreach ($items as $index => $item) {
                    $qty = $item->quantity_approved ?? $item->quantity;
                    $unitPrice = $item->sourceItem?->price ?? 0;
                    $writer->insertOne([
                        $index === 0 ? $transaction->id : '',
                        $index === 0 ? $transaction->created_at->format('Y-m-d') : '',
                        $index === 0 ? 'Transfer Charge' : '',
                        $safe($item->source_item_name ?? $item->sourceItem?->name ?? ''),
                        $qty,
                        number_format($unitPrice, 2),
                        $index === 0 ? number_format($transaction->amount, 2) : '',
                        $safe($item->sourceItem?->categories->map(fn ($c) => $c->getFullPath())->join('; ') ?? ''),
                        $safe($item->destinationItem?->categories->map(fn ($c) => $c->getFullPath())->join('; ') ?? ''),
                        $index === 0 ? $safe($transaction->performedBy?->name ?? '') : '',
                        $index === 0 ? $safe($transaction->performedByLocation?->name ?? '') : '',
                    ]);
                }
            } else {
                $writer->insertOne([
                    $transaction->id,
                    $transaction->created_at->format('Y-m-d'),
                    ucfirst($transaction->type),
                    $safe($transaction->description ?? ''),
                    '', '',
                    number_format($transaction->amount, 2),
                    '', '',
                    $safe($transaction->performedBy?->name ?? ''),
                    $safe($transaction->performedByLocation?->name ?? ''),
                ]);
            }
        }

        $partnerName = $trustRelationship->requester_location_id === $location->id
            ? $trustRelationship->requestedLocation->name
            : $trustRelationship->requesterLocation->name;

        $filename = 'trust-transactions-' . Str::slug($partnerName) . '-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(fn () => print($writer->toString()), $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
