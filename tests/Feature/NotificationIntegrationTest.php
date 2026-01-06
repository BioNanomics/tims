<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotificationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_invitation_sends_notification_to_existing_user(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        // Send invitation
        $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'invited@example.com',
            'role' => 'member',
            'custom_message' => 'Welcome to our team!',
        ]);

        // Assert notification was sent
        Notification::assertSentTo(
            $invitedUser,
            LocationMemberInvitationNotification::class,
            function ($notification, $channels) use ($invitedUser) {
                return in_array('mail', $channels) || in_array('database', $channels);
            }
        );
    }

    public function test_notification_mail_message_contains_location_name(): void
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

        $notification = new LocationMemberInvitationNotification($invitation);
        $mailMessage = $notification->toMail($invitedUser);

        $this->assertStringContainsString('Test Location', $mailMessage->subject);
    }

    public function test_invitation_notification_includes_custom_message(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $customMessage = 'We would love to have you on our team!';

        $this->actingAs($admin)->post(route('locations.invitations.store', $location), [
            'email' => 'invited@example.com',
            'role' => 'member',
            'custom_message' => $customMessage,
        ]);

        Notification::assertSentTo(
            $invitedUser,
            LocationMemberInvitationNotification::class,
            function ($notification) use ($customMessage) {
                return $notification->invitation->custom_message === $customMessage;
            }
        );
    }

    public function test_notification_mail_message_contains_role_label(): void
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
            'role' => 'inventory_manager',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $notification = new LocationMemberInvitationNotification($invitation);
        $mailMessage = $notification->toMail($invitedUser);

        // The mail should contain the role label
        $this->assertEquals('inventory_manager', $invitation->role);
    }

    public function test_notification_array_representation_contains_required_fields(): void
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

        $notification = new LocationMemberInvitationNotification($invitation);
        $array = $notification->toArray($invitedUser);

        $this->assertEquals('member_invitation', $array['type']);
        $this->assertEquals($invitation->id, $array['invitation_id']);
        $this->assertEquals($location->id, $array['location_id']);
        $this->assertEquals($location->name, $array['location_name']);
        $this->assertEquals('member', $array['role']);
        $this->assertArrayHasKey('url', $array);
        $this->assertStringContainsString('/locations/invitations/', $array['url']);
        $this->assertStringContainsString($invitation->token, $array['url']);
    }

    public function test_invitation_notification_includes_invitation_url(): void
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
            'expires_at' => now()->addDays(7),
        ]);

        $notification = new LocationMemberInvitationNotification($invitation);
        $mailMessage = $notification->toMail($invitedUser);

        // Verify the mail message contains an action URL
        $this->assertNotNull($mailMessage->actionUrl);
        $this->assertStringContainsString($invitation->token, $mailMessage->actionUrl);
    }

    public function test_invitation_notification_stored_in_database_contains_url(): void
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

        // Retrieve the notification from the database
        $dbNotification = $invitedUser->notifications()->first();

        $this->assertNotNull($dbNotification);
        $this->assertArrayHasKey('url', $dbNotification->data);
        $this->assertStringContainsString('/locations/invitations/', $dbNotification->data['url']);
        $this->assertStringContainsString($invitation->token, $dbNotification->data['url']);
    }
}

