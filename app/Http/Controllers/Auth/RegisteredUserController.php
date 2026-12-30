<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\LocationMemberAuditLog;
use App\Models\User;
use App\Services\LocationJoinService;
use App\Support\SignupInvitation;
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

/**
 * TIMS is invite-only (#255): an account can only be created through a founder invitation, an
 * emailed invitation to a team, or a team's join link.
 */
class RegisteredUserController extends Controller
{
    /**
     * Display the registration view, or say that TIMS is invite-only without a valid
     * invitation. An emailed invitation's address is filled in and locked.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $invitation = SignupInvitation::fromRequest($request);

        if (! $invitation) {
            return Inertia::render('Auth/InviteOnly', [
                'badLink' => SignupInvitation::parameter($request)[0] !== null,
            ]);
        }

        if ($invitation->email() !== null && $account = User::withTrashed()->where('email', $invitation->email())->first()) {
            return $this->accountExists($request, $invitation, $account);
        }

        return Inertia::render('Auth/Register', [
            'invitation' => [
                'type' => $invitation->type,
                'token' => $invitation->model->token,
                'email' => $invitation->email(),
                'team' => $invitation->type === SignupInvitation::FOUNDER ? null : $invitation->model->location->name,
            ],
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $invitation = SignupInvitation::fromRequest($request);
        if (! $invitation) {
            return $this->backToRegister($request);
        }

        $request->merge(['email' => strtolower((string) $request->input('email'))]);

        $request->validate([
            'name' => 'required|string|max:255',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // An emailed invitation always registers the address it was sent to.
        ] + ($invitation->email() === null ? ['email' => 'required|string|email|max:255|unique:'.User::class] : []));

        $result = DB::transaction(function () use ($request) {
            // Checked again with its row locked, in case it was used a moment ago.
            $invitation = SignupInvitation::fromRequest($request, lock: true);
            $email = $invitation?->email() ?? $request->input('email');

            if (! $invitation || User::withTrashed()->where('email', $email)->exists()) {
                return null;
            }

            $user = User::create([
                'name' => $request->name,
                'email' => $email,
                'password' => Hash::make($request->password),
            ]);

            // Following the emailed link already confirmed the address.
            if ($invitation->email() !== null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            return [$user, $this->accept($invitation, $user)];
        });

        if (! $result) {
            return $this->backToRegister($request);
        }

        [$user, $redirect] = $result;

        event(new Registered($user));

        Auth::login($user);

        // The invitation is done, so don't return to its page after signing in or verifying.
        $request->session()->forget('url.intended');

        return $redirect;
    }

    /**
     * Use the invitation for the new account, and say where they go next.
     */
    private function accept(SignupInvitation $invitation, User $user): RedirectResponse
    {
        $model = $invitation->model;

        if ($invitation->type === SignupInvitation::FOUNDER) {
            $model->update([
                'status' => 'accepted',
                'accepted_at' => now(),
                'accepted_by_user_id' => $user->id,
            ]);

            return redirect()->route('locations.create')
                ->with('success', 'Welcome to TIMS! Set up your team to get started.');
        }

        if ($invitation->type === SignupInvitation::MEMBER) {
            $model->accept($user);
            LocationMemberAuditLog::log(
                $model->location,
                $user,
                'invitation_accepted',
                $user,
                null,
                ['role' => $model->role],
                ['invitation_id' => $model->id]
            );

            return redirect()->route('locations.show', $model->location)
                ->with('success', "Welcome to TIMS! You've joined {$model->location->name}.");
        }

        app(LocationJoinService::class)->requestToJoin($model, $user);

        return redirect()->route('verification.notice')
            ->with('success', "Your request to join {$model->location->name} was sent. A team admin needs to approve it.");
    }

    /**
     * The registration page works out what to say about the invitation, if there is one.
     */
    private function backToRegister(Request $request): RedirectResponse
    {
        [$type, $token] = SignupInvitation::parameter($request);

        return redirect()->route('register', $type ? [$type => $token] : []);
    }

    /**
     * The invited address already has an account. For a team invitation they log in and accept
     * it there.
     */
    private function accountExists(Request $request, SignupInvitation $invitation, User $account): RedirectResponse
    {
        if ($account->trashed()) {
            return redirect()->route('login')
                ->with('error', "The account for {$account->email} was deleted, so this invitation can't be used. Ask for one sent to another address.");
        }

        if ($invitation->type === SignupInvitation::MEMBER) {
            $request->session()->put('url.intended', $invitation->model->getInvitationUrl());

            return redirect()->route('login')
                ->with('status', "You already have an account. Log in to join {$invitation->model->location->name}.");
        }

        return redirect()->route('login')
            ->with('status', 'You already have an account. Log in to continue.');
    }
}
