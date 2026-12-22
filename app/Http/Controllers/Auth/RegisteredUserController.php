<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\FounderInvitation;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view. With a founder invitation token (#256) the invited
     * email is filled in and locked.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $founderInvitation = null;
        if ($request->filled('founder_invitation')) {
            $invitation = FounderInvitation::findValid($request->query('founder_invitation'));
            if (! $invitation) {
                return redirect()->route('login')
                    ->with('error', 'This invitation link is invalid, has expired or was already used.');
            }
            $founderInvitation = ['token' => $invitation->token, 'email' => $invitation->email];
        }

        return Inertia::render('Auth/Register', [
            'founderInvitation' => $founderInvitation,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => strtolower((string) $request->input('email'))]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'founder_invitation' => 'nullable|string',
        ]);

        if ($request->filled('founder_invitation')) {
            return $this->registerFounder($request);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));

        Auth::login($user);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Register through a founder invitation (#256): the account gets the invited email
     * (already confirmed by following the emailed link), the invitation is used up, and
     * the new user goes straight to setting up their team.
     */
    private function registerFounder(Request $request): RedirectResponse
    {
        $user = DB::transaction(function () use ($request) {
            $invitation = FounderInvitation::where('token', $request->input('founder_invitation'))
                ->lockForUpdate()
                ->first();

            // Someone may have signed up with this email some other way since it was sent.
            if (! $invitation?->isValid() || User::where('email', $invitation->email)->exists()) {
                return null;
            }

            $user = User::create([
                'name' => $request->name,
                'email' => $invitation->email,
                'password' => Hash::make($request->password),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $invitation->update([
                'status' => 'accepted',
                'accepted_at' => now(),
                'accepted_by_user_id' => $user->id,
            ]);

            return $user;
        });

        if (! $user) {
            return redirect()->route('login')
                ->with('error', 'This invitation link is invalid, has expired or was already used.');
        }

        event(new Registered($user));

        Auth::login($user);

        return redirect()->route('locations.create')
            ->with('success', 'Welcome to TIMS! Set up your team to get started.');
    }
}
