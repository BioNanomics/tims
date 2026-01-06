<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationClickableTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_invitation_notification_page_shows_clickable_notification(): void
    {
        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $location = Location::factory()->create(['name' => 'Test Location']);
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

        // Send the notification
        $invitedUser->notify(new LocationMemberInvitationNotification($invitation));

        // Visit the notifications page as the invited user
        $response = $this->actingAs($invitedUser)->get(route('notifications.index'));

        $response->assertStatus(200);

        // Get the props passed to the Inertia page
        $props = $response->viewData('page')['props'];

        // Verify the notification data structure
        $this->assertArrayHasKey('notifications', $props);
        $this->assertCount(1, $props['notifications']['data']);

        $notification = $props['notifications']['data'][0];

        // Verify the notification has the required fields
        $this->assertArrayHasKey('data', $notification);
        $this->assertArrayHasKey('url', $notification['data']);
        $this->assertArrayHasKey('title', $notification['data']);
        $this->assertArrayHasKey('message', $notification['data']);

        // Verify the URL is correct
        $this->assertStringContainsString('/locations/invitations/', $notification['data']['url']);
        $this->assertStringContainsString($invitation->token, $notification['data']['url']);

        // Verify the title and message
        $this->assertEquals('Location Invitation', $notification['data']['title']);
        $this->assertStringContainsString('Test Location', $notification['data']['message']);
    }

    public function test_clicking_notification_marks_as_read_and_navigates(): void
    {
        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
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

        // Send the notification
        $invitedUser->notify(new LocationMemberInvitationNotification($invitation));

        $dbNotification = $invitedUser->notifications()->first();

        // Verify notification is unread
        $this->assertNull($dbNotification->read_at);

        // Mark as read
        $response = $this->actingAs($invitedUser)
            ->patch(route('notifications.read', $dbNotification->id));

        $response->assertRedirect();

        // Verify notification is now read
        $dbNotification->refresh();
        $this->assertNotNull($dbNotification->read_at);
    }

    public function test_invitation_url_is_accessible(): void
    {
        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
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

        // Visit the invitation URL
        $response = $this->actingAs($invitedUser)
            ->get('/locations/invitations/' . $invitation->token);

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/Invitation')
            ->has('invitation')
            ->has('location')
        );
    }
}

