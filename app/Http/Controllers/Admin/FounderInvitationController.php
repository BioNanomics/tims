<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FounderInvitation;
use App\Models\User;
use App\Notifications\FounderInvitationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Global admins invite someone new to sign up and create their own team (#256).
 */
class FounderInvitationController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', FounderInvitation::class);

        $invitations = FounderInvitation::pending()
            ->with('invitedBy:id,name')
            ->latest()
            ->get()
            ->map(fn (FounderInvitation $invitation) => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'note' => $invitation->note,
                'invited_by' => $invitation->invitedBy?->name,
                'created_at' => $invitation->created_at->toISOString(),
                'last_sent_at' => $invitation->last_sent_at?->toISOString(),
                'expires_at' => $invitation->expires_at->toISOString(),
                'expired' => $invitation->expires_at->isPast(),
            ]);

        return Inertia::render('Admin/FounderInvitations/Index', [
            'invitations' => $invitations,
            'expiresAfterDays' => FounderInvitation::EXPIRES_AFTER_DAYS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', FounderInvitation::class);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'note' => 'nullable|string|max:1000',
        ]);
        $email = strtolower(trim($validated['email']));

        // Only global admins see this, so saying an account exists is fine (Mady, 2026-11-14).
        if (User::where('email', $email)->exists()) {
            return back()->withErrors(['email' => 'This email already has a TIMS account. Invite them to a team from that team\'s Members page instead.']);
        }

        if (FounderInvitation::pending()->where('email', $email)->where('expires_at', '>', now())->exists()) {
            return back()->withErrors(['email' => 'An invitation to this email is already waiting. Resend it from the list below.']);
        }

        // An earlier invitation to this email that expired is reused with a new link, so the
        // email never has two pending invitations (resending the old one would revive its link).
        $invitation = DB::transaction(function () use ($email, $validated, $request) {
            $expired = FounderInvitation::pending()->where('email', $email)->latest('id')->lockForUpdate()->get();
            $attributes = [
                'token' => FounderInvitation::generateToken(),
                'note' => $validated['note'] ?? null,
                'invited_by_user_id' => $request->user()->id,
                'expires_at' => now()->addDays(FounderInvitation::EXPIRES_AFTER_DAYS),
            ];

            if ($reused = $expired->shift()) {
                $expired->each->update(['status' => 'revoked']);
                $reused->update($attributes);

                return $reused;
            }

            return FounderInvitation::create(['email' => $email] + $attributes);
        });

        return $this->send($invitation, 'Invitation sent to '.$email.'.');
    }

    /**
     * Send the invitation again, with a fresh expiry date.
     */
    public function resend(FounderInvitation $invitation): RedirectResponse
    {
        Gate::authorize('update', $invitation);

        if ($invitation->status !== 'pending') {
            return back()->with('error', 'This invitation was already used or revoked.');
        }

        if (User::where('email', $invitation->email)->exists()) {
            return back()->with('error', 'This email has a TIMS account now, so the invitation can\'t be used. Revoke it.');
        }

        $invitation->update(['expires_at' => now()->addDays(FounderInvitation::EXPIRES_AFTER_DAYS)]);

        return $this->send($invitation, 'Invitation sent again to '.$invitation->email.'.');
    }

    /**
     * Revoke a pending invitation so its link no longer works.
     */
    public function destroy(FounderInvitation $invitation): RedirectResponse
    {
        Gate::authorize('delete', $invitation);

        if ($invitation->status !== 'pending') {
            return back()->with('error', 'This invitation was already used or revoked.');
        }

        $invitation->update(['status' => 'revoked']);

        return redirect()->route('admin.founder-invitations.index')
            ->with('success', 'Invitation to '.$invitation->email.' revoked.');
    }

    private function send(FounderInvitation $invitation, string $message): RedirectResponse
    {
        try {
            Notification::route('mail', $invitation->email)
                ->notify(new FounderInvitationNotification($invitation));
            $invitation->update(['last_sent_at' => now()]);
        } catch (\Throwable $e) {
            Log::channel('notifications')->error('Failed to send founder invitation', [
                'invitation_id' => $invitation->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('admin.founder-invitations.index')
                ->with('warning', 'Invitation saved, but the email may not have been sent. Try Resend.');
        }

        return redirect()->route('admin.founder-invitations.index')->with('success', $message);
    }
}
