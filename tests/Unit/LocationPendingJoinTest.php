<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationPendingJoinTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_token_creates_unique_token(): void
    {
        $token1 = LocationPendingJoin::generateToken();
        $token2 = LocationPendingJoin::generateToken();

        $this->assertIsString($token1);
        $this->assertIsString($token2);
        $this->assertNotEquals($token1, $token2);
        $this->assertEquals(64, strlen($token1)); // 32 bytes = 64 hex characters
    }

    public function test_is_valid_returns_true_for_pending_non_expired(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'test@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $this->assertTrue($invitation->isValid());
    }

    public function test_is_valid_returns_false_for_expired(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'test@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->subDays(1),
        ]);

        $this->assertFalse($invitation->isValid());
    }

    public function test_is_valid_returns_false_for_non_pending_status(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'test@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'accepted',
            'expires_at' => now()->addDays(7),
        ]);

        $this->assertFalse($invitation->isValid());
    }

    public function test_accept_adds_user_to_location(): void
    {
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $invitation = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'invited@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $admin->id,
            'user_id' => $invitedUser->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $invitation->accept($invitedUser);

        $this->assertTrue($location->hasUser($invitedUser));
        $this->assertEquals('accepted', $invitation->status);
        $this->assertNotNull($invitation->responded_at);
    }

    public function test_approve_adds_user_to_location(): void
    {
        $requestingUser = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $joinRequest = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'join_link_request',
            'email' => $requestingUser->email,
            'user_id' => $requestingUser->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $joinRequest->approve($admin);

        $this->assertTrue($location->hasUser($requestingUser));
        $this->assertEquals('approved', $joinRequest->status);
        $this->assertEquals($admin->id, $joinRequest->responded_by_user_id);
        $this->assertNotNull($joinRequest->responded_at);
    }

    public function test_reject_does_not_add_user_to_location(): void
    {
        $requestingUser = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $joinRequest = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'join_link_request',
            'email' => $requestingUser->email,
            'user_id' => $requestingUser->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $joinRequest->reject($admin);

        $this->assertFalse($location->hasUser($requestingUser));
        $this->assertEquals('rejected', $joinRequest->status);
        $this->assertEquals($admin->id, $joinRequest->responded_by_user_id);
        $this->assertNotNull($joinRequest->responded_at);
    }

    public function test_pending_scope(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        $pending = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'pending@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $expired = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'expired@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'pending',
            'expires_at' => now()->subDays(1),
        ]);

        $accepted = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'email_invitation',
            'email' => 'accepted@example.com',
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $user->id,
            'role' => 'member',
            'status' => 'accepted',
            'expires_at' => now()->addDays(7),
        ]);

        $pendingInvitations = LocationPendingJoin::pending()->get();

        $this->assertCount(1, $pendingInvitations);
        $this->assertTrue($pendingInvitations->contains($pending));
        $this->assertFalse($pendingInvitations->contains($expired));
        $this->assertFalse($pendingInvitations->contains($accepted));
    }
}

