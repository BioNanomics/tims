<?php

namespace Tests\Feature;

use App\Models\FounderInvitation;
use App\Models\User;
use App\Notifications\FounderInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Global admins invite someone new to sign up and create their own team (#256).
 */
class FounderInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function invite(string $email = 'new.founder@example.com', ?string $note = 'Welcome aboard'): FounderInvitation
    {
        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.store'), ['email' => $email, 'note' => $note])
            ->assertRedirect(route('admin.founder-invitations.index'))
            ->assertSessionHas('success');

        return FounderInvitation::where('email', strtolower($email))->latest('id')->firstOrFail();
    }

    private function register(FounderInvitation $invitation, array $overrides = [])
    {
        return $this->post(route('register'), array_merge([
            'name' => 'New Founder',
            'email' => $invitation->email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'founder_invitation' => $invitation->token,
        ], $overrides));
    }

    public function test_admin_can_invite_a_founder_and_the_email_is_sent(): void
    {
        $invitation = $this->invite('New.Founder@Example.com');

        $this->assertSame('new.founder@example.com', $invitation->email);
        $this->assertSame('pending', $invitation->status);
        $this->assertSame('Welcome aboard', $invitation->note);
        $this->assertSame($this->admin->id, $invitation->invited_by_user_id);
        $this->assertNotNull($invitation->last_sent_at);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $invitation->expires_at->timestamp, 5);

        Notification::assertSentOnDemand(
            FounderInvitationNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'new.founder@example.com'
                && $notification->invitation->is($invitation)
        );
    }

    public function test_the_email_links_to_the_invitation_and_says_team(): void
    {
        $invitation = $this->invite();

        $mail = (new FounderInvitationNotification($invitation))->toMail(new AnonymousNotifiable);

        $this->assertSame(route('founder-invitations.show', $invitation->token), $mail->actionUrl);
        $this->assertStringContainsString('team', $mail->subject);
        $this->assertStringNotContainsString('location', strtolower(implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines)));
    }

    public function test_an_email_that_already_has_an_account_is_refused_and_nothing_is_sent(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.store'), ['email' => 'Taken@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, FounderInvitation::count());
        Notification::assertNothingSent();
    }

    public function test_a_second_pending_invitation_to_the_same_email_is_refused(): void
    {
        $this->invite();

        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.store'), ['email' => 'new.founder@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame(1, FounderInvitation::count());
    }

    public function test_admin_sees_pending_invitations(): void
    {
        $this->invite('one@example.com');
        $this->invite('two@example.com');
        $revoked = $this->invite('three@example.com');
        $revoked->update(['status' => 'revoked']);

        $this->actingAs($this->admin)
            ->get(route('admin.founder-invitations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FounderInvitations/Index')
                ->has('invitations', 2));
    }

    public function test_resend_sends_again_with_a_fresh_expiry(): void
    {
        $invitation = $this->invite();
        $invitation->update(['expires_at' => now()->subDay()]);

        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.resend', $invitation))
            ->assertSessionHas('success');

        $this->assertTrue($invitation->fresh()->isValid());
        Notification::assertSentOnDemandTimes(FounderInvitationNotification::class, 2);
    }

    public function test_revoked_invitation_link_no_longer_works(): void
    {
        $invitation = $this->invite();

        $this->actingAs($this->admin)
            ->delete(route('admin.founder-invitations.destroy', $invitation))
            ->assertSessionHas('success');
        $this->assertSame('revoked', $invitation->fresh()->status);

        auth()->logout();
        $this->get(route('founder-invitations.show', $invitation->token))->assertRedirect(route('login'));
        $this->register($invitation->fresh())->assertRedirect(route('login'));
        $this->assertNull(User::where('email', $invitation->email)->first());

        // Revoked invitations can't be resent either.
        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.resend', $invitation))
            ->assertSessionHas('error');
    }

    public function test_expired_invitation_can_not_be_used(): void
    {
        $invitation = $this->invite();
        $invitation->update(['expires_at' => now()->subMinute()]);
        auth()->logout();

        $this->get(route('founder-invitations.show', $invitation->token))->assertRedirect(route('login'));
        $this->get(route('register', ['founder_invitation' => $invitation->token]))->assertRedirect(route('login'));
        $this->register($invitation)->assertRedirect(route('login'));

        $this->assertNull(User::where('email', $invitation->email)->first());
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_accepting_registers_the_founder_and_lands_on_create_location(): void
    {
        $invitation = $this->invite();
        auth()->logout();

        $this->get(route('founder-invitations.show', $invitation->token))
            ->assertRedirect(route('register', ['founder_invitation' => $invitation->token]));

        $this->get(route('register', ['founder_invitation' => $invitation->token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Register')
                ->where('founderInvitation.email', 'new.founder@example.com'));

        $this->register($invitation)->assertRedirect(route('locations.create'));

        $user = User::where('email', 'new.founder@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->isAdmin());

        $invitation->refresh();
        $this->assertSame('accepted', $invitation->status);
        $this->assertSame($user->id, $invitation->accepted_by_user_id);

        // Signed in and verified, so the create-location page opens.
        $this->get(route('locations.create'))->assertOk();
    }

    public function test_the_account_gets_the_invited_email_even_if_another_is_sent(): void
    {
        $invitation = $this->invite();
        auth()->logout();

        $this->register($invitation, ['email' => 'someone.else@example.com'])->assertRedirect(route('locations.create'));

        $this->assertNotNull(User::where('email', 'new.founder@example.com')->first());
        $this->assertNull(User::where('email', 'someone.else@example.com')->first());
    }

    public function test_an_invitation_registers_only_one_account(): void
    {
        $invitation = $this->invite();
        auth()->logout();
        $this->register($invitation)->assertRedirect(route('locations.create'));

        auth()->logout();
        $this->register($invitation, ['email' => 'second@example.com'])->assertRedirect(route('login'));

        $this->assertSame(1, User::where('is_admin', false)->count());
    }

    public function test_signed_in_users_are_told_to_log_out_first(): void
    {
        $invitation = $this->invite();

        $this->actingAs(User::factory()->create())
            ->get(route('founder-invitations.show', $invitation->token))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('info');
    }

    public function test_non_admins_can_not_create_list_resend_or_revoke(): void
    {
        $invitation = $this->invite();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.founder-invitations.index'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.founder-invitations.store'), ['email' => 'x@example.com'])->assertForbidden();
        $this->actingAs($user)->post(route('admin.founder-invitations.resend', $invitation))->assertForbidden();
        $this->actingAs($user)->delete(route('admin.founder-invitations.destroy', $invitation))->assertForbidden();

        $this->assertFalse($user->can('viewAny', FounderInvitation::class));
        $this->assertTrue($this->admin->can('create', FounderInvitation::class));
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame(1, FounderInvitation::count());
    }

    public function test_normal_registration_still_works_without_a_token(): void
    {
        $this->post(route('register'), [
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertNotNull(User::where('email', 'regular@example.com')->first());
    }

    private const BAD_LINK_MESSAGE = 'This invitation link is invalid, has expired or was already used.';

    /**
     * Follow a bad invitation link to the login page and check it says why.
     */
    private function assertLoginShowsBadLinkMessage(string $url): void
    {
        $this->followingRedirects()
            ->get($url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('flash.error', self::BAD_LINK_MESSAGE));
    }

    public function test_bad_links_explain_why_on_the_login_page(): void
    {
        $expired = $this->invite('expired@example.com');
        $expired->update(['expires_at' => now()->subMinute()]);

        $revoked = $this->invite('revoked@example.com');
        $this->actingAs($this->admin)->delete(route('admin.founder-invitations.destroy', $revoked));

        $used = $this->invite('used@example.com');
        auth()->logout();
        $this->register($used)->assertRedirect(route('locations.create'));
        auth()->logout();

        foreach ([$expired, $revoked, $used] as $invitation) {
            $this->assertLoginShowsBadLinkMessage(route('founder-invitations.show', $invitation->token));
            $this->assertLoginShowsBadLinkMessage(route('register', ['founder_invitation' => $invitation->token]));
        }

        $this->assertLoginShowsBadLinkMessage(route('founder-invitations.show', 'not-a-real-token'));
    }

    public function test_registering_with_a_bad_link_explains_why_on_the_login_page(): void
    {
        $invitation = $this->invite();
        $invitation->update(['expires_at' => now()->subMinute()]);
        auth()->logout();

        $this->followingRedirects()
            ->post(route('register'), [
                'name' => 'New Founder',
                'email' => $invitation->email,
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'founder_invitation' => $invitation->token,
            ])
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('flash.error', self::BAD_LINK_MESSAGE));
    }

    public function test_inviting_again_after_expiry_reuses_the_old_invitation(): void
    {
        $old = $this->invite();
        $oldToken = $old->token;
        $old->update(['expires_at' => now()->subMinute()]);

        $again = $this->invite(note: 'Second try');

        $this->assertSame($old->id, $again->id);
        $this->assertSame(1, FounderInvitation::where('email', $old->email)->count());
        $this->assertSame('pending', $again->status);
        $this->assertNotSame($oldToken, $again->token);
        $this->assertTrue($again->expires_at->isFuture());
        $this->assertSame('Second try', $again->note);

        // Only the new link works, including after a resend.
        $this->actingAs($this->admin)
            ->post(route('admin.founder-invitations.resend', $again))
            ->assertSessionHas('success');
        auth()->logout();
        $this->get(route('founder-invitations.show', $oldToken))->assertRedirect(route('login'));
        $this->get(route('founder-invitations.show', $again->token))
            ->assertRedirect(route('register', ['founder_invitation' => $again->token]));
    }

    public function test_inviting_again_revokes_extra_expired_invitations(): void
    {
        // Rows left from before invitations were reused: two expired pending ones.
        $first = $this->invite();
        $first->update(['expires_at' => now()->subDays(2)]);
        $second = FounderInvitation::create([
            'email' => $first->email,
            'token' => FounderInvitation::generateToken(),
            'invited_by_user_id' => $this->admin->id,
            'expires_at' => now()->subDay(),
        ]);

        $again = $this->invite();

        $this->assertSame($second->id, $again->id);
        $this->assertSame('revoked', $first->fresh()->status);
        $this->assertSame(1, FounderInvitation::pending()->where('email', $first->email)->count());
    }
}
