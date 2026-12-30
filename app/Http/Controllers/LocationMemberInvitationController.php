<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\LocationMemberAuditLog;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use App\Support\SignupInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LocationMemberInvitationController extends Controller
{
    /**
     * Send an invitation to join a location.
     */
    public function store(Request $request, Location $location): RedirectResponse
    {
        Gate::authorize('inviteMembers', $location);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'role' => ['required', Rule::in(['admin', 'inventory_manager', 'member'])],
            'custom_message' => 'nullable|string|max:500',
        ]);

        $email = strtolower($validated['email']);

        // Check if user is already a member
        $existingUser = User::where('email', $email)->first();
        if ($existingUser && $location->hasUser($existingUser)) {
            return back()->withErrors(['email' => 'This user is already a member of this location.']);
        }

        // Check for pending invitation
        $pendingInvitation = LocationPendingJoin::where('location_id', $location->id)
            ->byEmail($email)
            ->pending()
            ->first();

        if ($pendingInvitation) {
            return back()->withErrors(['email' => 'An invitation has already been sent to this email.']);
        }

        // Create the invitation
        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => $email,
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $request->user()->id,
            'user_id' => $existingUser?->id,
            'role' => $validated['role'],
            'custom_message' => $validated['custom_message'] ?? null,
            'expires_at' => now()->addDays(7),
        ]);

        // Send notification
        try {
            if ($existingUser) {
                $existingUser->notify(new LocationMemberInvitationNotification($invitation));
            } else {
                // For non-users, we'll send a mail notification to the email
                \Illuminate\Support\Facades\Notification::route('mail', $email)
                    ->notify(new LocationMemberInvitationNotification($invitation));
            }
        } catch (\Throwable $e) {
            // Log the error but don't fail the invitation creation
            \Log::channel('notifications')->error('Failed to send location member invitation notification', [
                'invitation_id' => $invitation->id,
                'location_id' => $location->id,
                'email' => $email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Still show success since the invitation was created
            return redirect()->route('locations.users.index', $location)
                ->with('warning', 'Invitation created but notification email may not have been sent.');
        }

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $request->user(),
            'invited',
            $existingUser,
            null,
            ['email' => $email, 'role' => $validated['role']]
        );

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Invitation sent successfully.');
    }

    /**
     * Cancel a pending invitation.
     */
    public function destroy(Request $request, Location $location, LocationPendingJoin $invitation): RedirectResponse
    {
        Gate::authorize('inviteMembers', $location);

        if ($invitation->location_id !== $location->id) {
            abort(404);
        }

        // Check if already processed (not pending)
        if ($invitation->status !== 'pending') {
            return back()->withErrors(['invitation' => 'This invitation cannot be cancelled. It has already been processed.']);
        }

        // Check if already expired - still allow cancellation but inform user
        if ($invitation->expires_at && $invitation->expires_at->isPast()) {
            $invitation->update(['status' => 'expired']);
            return redirect()->route('locations.users.index', $location)
                ->with('info', 'Invitation was already expired and has been removed.');
        }

        $invitation->update(['status' => 'expired']);

        return redirect()->route('locations.users.index', $location)
            ->with('success', 'Invitation cancelled.');
    }

    /**
     * Show the invitation acceptance page.
     */
    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $invitation = LocationPendingJoin::byToken($token)
            ->with(['location', 'invitedBy'])
            ->first();

        // Someone signed out creates an account with the invited email (#255), or logs in. They may
        // already have an account under another address, so logging in comes back here.
        if (! $request->user()) {
            if (! $invitation?->isValid() || ! $invitation->location) {
                return redirect()->route('login')->with('error', 'This invitation link is invalid, has expired or was already used.');
            }

            $request->session()->put('url.intended', $invitation->getInvitationUrl());

            return redirect()->route('register', [SignupInvitation::MEMBER => $token]);
        }

        // This route skips the 'verified' middleware to let guests in, so check it here.
        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }

        if (!$invitation) {
            return redirect()->route('dashboard')
                ->with('error', 'Invalid invitation link.');
        }

        if (!$invitation->isValid()) {
            return redirect()->route('dashboard')
                ->with('error', 'This invitation has expired or is no longer valid.');
        }

        $user = auth()->user();

        // Check if user is already a member
        if ($invitation->location->hasUser($user)) {
            return redirect()->route('locations.show', $invitation->location)
                ->with('info', 'You are already a member of this location.');
        }

        return Inertia::render('Locations/Invitation', [
            'invitation' => [
                'id' => $invitation->id,
                'token' => $token,
                'role' => $invitation->role,
                'custom_message' => $invitation->custom_message,
                'invited_by' => $invitation->invitedBy?->name,
                'expires_at' => $invitation->expires_at->toISOString(),
            ],
            'location' => [
                'id' => $invitation->location->id,
                'name' => $invitation->location->name,
                'description' => $invitation->location->description,
            ],
        ]);
    }

    /**
     * Accept an invitation.
     */
    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = LocationPendingJoin::byToken($token)->with('location')->first();

        if (!$invitation || !$invitation->isValid()) {
            return redirect()->route('dashboard')
                ->with('error', 'This invitation is invalid or has expired.');
        }

        $user = $request->user();
        $location = $invitation->location;

        // Accept the invitation (this also adds the user to the location)
        $invitation->accept($user);

        // Log the action
        LocationMemberAuditLog::log(
            $location,
            $user,
            'invitation_accepted',
            $user,
            null,
            ['role' => $invitation->role],
            ['invitation_id' => $invitation->id]
        );

        return redirect()->route('locations.show', $location)
            ->with('success', 'You have successfully joined ' . $location->name . '!');
    }
}

