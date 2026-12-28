<?php

namespace App\Http\Controllers;

use App\Models\FounderInvitation;
use App\Support\SignupInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link in a founder invitation email (#256). It leads to registration with the
 * invited email locked; RegisteredUserController finishes the invitation.
 */
class FounderInvitationController extends Controller
{
    public function show(Request $request, string $token): RedirectResponse
    {
        if (! FounderInvitation::findValid($token)) {
            return redirect()->route($request->user() ? 'dashboard' : 'login')
                ->with('error', 'This invitation link is invalid, has expired or was already used.');
        }

        if ($request->user()) {
            return redirect()->route('dashboard')
                ->with('info', 'This invitation is for creating a new account. Log out first to use it.');
        }

        return redirect()->route('register', [SignupInvitation::FOUNDER => $token]);
    }
}
