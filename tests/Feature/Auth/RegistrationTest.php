<?php

namespace Tests\Feature\Auth;

use App\Models\FounderInvitation;
use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationJoinRequestNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Accounts can only be created with an invitation or a join link (#255). */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $team;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create();
        $this->team = Location::factory()->create(['name' => 'Team Alpha']);
        $this->team->addUser($this->admin, 'admin');
    }

    private function memberInvitation(array $overrides = []): LocationPendingJoin
    {
        return LocationPendingJoin::create($overrides + [
            'location_id' => $this->team->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $this->admin->id,
            'role' => 'inventory_manager',
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function joinLink(array $overrides = []): LocationJoinToken
    {
        return LocationJoinToken::create($overrides + [
            'location_id' => $this->team->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $this->admin->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);
    }

    private function founderInvitation(array $overrides = []): FounderInvitation
    {
        return FounderInvitation::create($overrides + [
            'email' => 'founder@example.com',
            'token' => FounderInvitation::generateToken(),
            'invited_by_user_id' => $this->admin->id,
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function register(array $input = [])
    {
        return $this->post('/register', $input + [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
    }

    private function assertInviteOnly(string $url, bool $badLink): void
    {
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/InviteOnly')->where('badLink', $badLink));
    }

    public function test_registration_is_closed_without_an_invitation(): void
    {
        $this->assertInviteOnly('/register', badLink: false);

        $this->register()->assertRedirect(route('register'));

        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_bad_invitations_and_links_cannot_register(): void
    {
        $deletedTeam = Location::factory()->create();
        $bad = [
            'founder_invitation' => [
                'nope',
                $this->founderInvitation(['expires_at' => now()->subMinute()])->token,
                $this->founderInvitation(['status' => 'revoked'])->token,
            ],
            'member_invitation' => [
                'nope',
                $this->memberInvitation(['expires_at' => now()->subMinute()])->token,
                $this->memberInvitation(['status' => 'accepted'])->token,
                $this->memberInvitation(['location_id' => $deletedTeam->id])->token,
                // One kind of token doesn't work as another.
                $this->joinLink()->token,
            ],
            'join_link' => [
                'nope',
                $this->joinLink(['expires_at' => now()->subMinute()])->token,
                $this->joinLink(['is_active' => false])->token,
                $this->joinLink(['max_uses' => 2, 'uses_count' => 2])->token,
                $this->joinLink(['location_id' => $deletedTeam->id])->token,
            ],
        ];
        $deletedTeam->delete();

        foreach ($bad as $type => $tokens) {
            foreach ($tokens as $token) {
                $url = route('register', [$type => $token]);
                $this->assertInviteOnly($url, badLink: true);
                $this->register([$type => $token])->assertRedirect($url);
            }
        }
        // Not a token at all.
        $this->register(['join_link' => ['x']])->assertRedirect(route('register'));

        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_an_emailed_team_invitation_registers_the_invited_address_into_the_team(): void
    {
        $invitation = $this->memberInvitation();

        $this->get(route('locations.invitations.show', $invitation->token))
            ->assertRedirect(route('register', ['member_invitation' => $invitation->token]));
        $this->get(route('register', ['member_invitation' => $invitation->token]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('invitation.email', 'invited@example.com')
                ->where('invitation.team', 'Team Alpha'));

        // Another address is ignored.
        $this->register(['member_invitation' => $invitation->token, 'email' => 'other@example.com'])
            ->assertRedirect(route('locations.show', $this->team));

        $user = User::where('email', 'invited@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($this->team->fresh()->userHasRole($user, 'inventory_manager'));
        $this->assertSame(['accepted', $user->id], [$invitation->fresh()->status, $invitation->fresh()->user_id]);
        $this->assertDatabaseMissing('users', ['email' => 'other@example.com']);
        $this->get(route('locations.show', $this->team))->assertOk();

        // One account only.
        auth()->logout();
        $this->register(['member_invitation' => $invitation->token, 'email' => 'other@example.com'])->assertRedirect();
        $this->assertGuest();
        $this->assertSame(2, User::count());
    }

    public function test_an_invited_person_with_an_account_logs_in_instead(): void
    {
        $user = User::factory()->create(['email' => 'invited@example.com']);
        $invitation = $this->memberInvitation();

        $this->followingRedirects()->get(route('locations.invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login')->where('status', 'You already have an account. Log in to join Team Alpha.'));

        // Logging in leads back to the invitation.
        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!'])->assertRedirect($invitation->getInvitationUrl());
        $this->get($invitation->getInvitationUrl())->assertInertia(fn (Assert $page) => $page->component('Locations/Invitation'));
    }

    public function test_an_invited_person_can_log_in_with_a_different_address(): void
    {
        $user = User::factory()->create(['email' => 'personal@example.com']);
        $invitation = $this->memberInvitation();

        // The invited address has no account, so they see the registration page and choose to log in.
        $this->followingRedirects()->get($invitation->getInvitationUrl())
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Register'));
        $this->get('/login')->assertOk();

        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!'])->assertRedirect($invitation->getInvitationUrl());
        $this->get($invitation->getInvitationUrl())->assertInertia(fn (Assert $page) => $page->component('Locations/Invitation'));
        $this->post(route('locations.invitations.accept', $invitation->token))->assertRedirect(route('locations.show', $this->team));
        $this->assertTrue($this->team->fresh()->userHasRole($user, 'inventory_manager'));
    }

    public function test_an_invitation_for_a_deleted_account_says_so(): void
    {
        User::factory()->create(['email' => 'invited@example.com'])->delete();
        $invitation = $this->memberInvitation();

        $this->get(route('register', ['member_invitation' => $invitation->token]))
            ->assertRedirect(route('login'))->assertSessionHas('error');
        $this->register(['member_invitation' => $invitation->token])->assertRedirect();
        $this->assertGuest();
    }

    public function test_an_unverified_user_still_verifies_before_seeing_an_invitation(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->get(route('locations.invitations.show', $this->memberInvitation()->token))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_a_join_link_registers_any_address_and_sends_a_request(): void
    {
        $link = $this->joinLink(['max_uses' => 5]);

        $this->get($link->getJoinUrl())->assertInertia(fn (Assert $page) => $page
            ->component('Auth/JoinLink')->where('team.name', 'Team Alpha')->where('token', $link->token));
        $this->get(route('register', ['join_link' => $link->token]))->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Register')->where('invitation.email', null));

        $this->register(['join_link' => $link->token, 'email' => 'John.Doe@Email.com'])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('success')
            ->assertSessionMissing('url.intended');

        $user = User::where('email', 'john.doe@email.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmail::class);

        // An admin still has to approve.
        $this->assertFalse($this->team->fresh()->hasUser($user));
        $request = LocationPendingJoin::where('user_id', $user->id)->sole();
        $this->assertSame(['join_link_request', 'pending', 'member'], [$request->type, $request->status, $request->role]);
        $this->assertSame(1, $link->fresh()->uses_count);
        Notification::assertSentTo($this->admin, LocationJoinRequestNotification::class);
    }

    public function test_each_new_account_takes_one_of_the_join_links_uses(): void
    {
        $link = $this->joinLink(['max_uses' => 2]);

        foreach (['one', 'two', 'three'] as $name) {
            $this->register(['join_link' => $link->token, 'email' => "{$name}@example.com"]);
            auth()->logout();
        }

        $this->assertSame(['one@example.com', 'two@example.com'], User::where('id', '!=', $this->admin->id)->orderBy('id')->pluck('email')->all());
        $this->assertSame(2, $link->fresh()->uses_count);
    }

    public function test_a_failed_registration_does_not_use_up_the_link(): void
    {
        $link = $this->joinLink(['max_uses' => 1]);

        $this->register(['join_link' => $link->token, 'email' => strtoupper($this->admin->email)])->assertSessionHasErrors('email');
        $this->register(['join_link' => $link->token, 'password_confirmation' => 'different'])->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertSame(0, $link->fresh()->uses_count);
    }

    public function test_someone_with_an_account_can_log_in_from_a_join_link(): void
    {
        $user = User::factory()->create();
        $link = $this->joinLink();

        $this->get($link->getJoinUrl())->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!'])->assertRedirect($link->getJoinUrl());
        $this->get($link->getJoinUrl())->assertInertia(fn (Assert $page) => $page->component('Locations/Join'));
    }

    public function test_guests_with_a_bad_link_are_told_on_the_login_page(): void
    {
        $deletedTeam = Location::factory()->create();
        $deletedTeam->delete();

        foreach ([
            $this->joinLink(['is_active' => false])->getJoinUrl(),
            $this->memberInvitation(['expires_at' => now()->subMinute()])->getInvitationUrl(),
            $this->memberInvitation(['location_id' => $deletedTeam->id])->getInvitationUrl(),
        ] as $url) {
            $this->get($url)->assertRedirect(route('login'))->assertSessionHas('error')->assertSessionMissing('url.intended');
        }
    }

    public function test_the_home_page_goes_to_login_or_the_dashboard(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->actingAs($this->admin)->get('/')->assertRedirect(route('dashboard'));
    }
}
