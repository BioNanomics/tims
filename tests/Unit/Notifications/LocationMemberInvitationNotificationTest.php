<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\LocationMemberInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Tests\TestCase;

class LocationMemberInvitationNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $inviter;
    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->inviter = User::factory()->create(['name' => 'Jane Admin']);
        $this->location = Location::factory()->create(['name' => 'Research Lab']);
    }

    private function createInvitation(array $overrides = []): LocationPendingJoin
    {
        return LocationPendingJoin::create(array_merge([
            'location_id' => $this->location->id,
            'email' => $this->user->email,
            'token' => LocationPendingJoin::generateToken(),
            'invited_by_user_id' => $this->inviter->id,
            'user_id' => $this->user->id,
            'status' => 'pending',
            'role' => 'member',
            'custom_message' => null,
            'expires_at' => now()->addDays(7),
            'type' => 'email_invitation',
        ], $overrides));
    }

    // ─── via() ─────────────────────────────────────────────────────────

    public function test_via_returns_mail_only_for_non_user_notifiable(): void
    {
        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $anonymous = new AnonymousNotifiable();
        $anonymous->route('mail', 'someone@example.com');

        $channels = $notification->via($anonymous);

        $this->assertEquals(['mail'], $channels);
    }

    public function test_via_returns_both_channels_by_default_for_user(): void
    {
        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_in_app_preference_for_user(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'member_invitation',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_email_preference_for_user(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'member_invitation',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_includes_role_label_for_admin(): void
    {
        $invitation = $this->createInvitation(['role' => 'admin']);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Admin', $rendered);
    }

    public function test_to_mail_includes_role_label_for_inventory_manager(): void
    {
        $invitation = $this->createInvitation(['role' => 'inventory_manager']);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Inventory Manager', $rendered);
    }

    public function test_to_mail_includes_role_label_for_member(): void
    {
        $invitation = $this->createInvitation(['role' => 'member']);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Member', $rendered);
    }

    public function test_to_mail_falls_back_to_raw_role_key_for_unknown_role(): void
    {
        $invitation = $this->createInvitation(['role' => 'viewer']);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('viewer', $rendered);
    }

    public function test_to_mail_includes_custom_message(): void
    {
        $invitation = $this->createInvitation([
            'custom_message' => 'Welcome aboard, glad to have you!',
        ]);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Welcome aboard, glad to have you!', $rendered);
        $this->assertStringContainsString('Message from the inviter', $rendered);
    }

    public function test_to_mail_omits_custom_message_when_null(): void
    {
        $invitation = $this->createInvitation(['custom_message' => null]);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringNotContainsString('Message from the inviter', $rendered);
    }

    public function test_to_mail_includes_expiration_date(): void
    {
        $expiresAt = now()->addDays(7);
        $invitation = $this->createInvitation(['expires_at' => $expiresAt]);
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString($expiresAt->format('F j, Y'), $rendered);
    }

    public function test_to_mail_includes_invitation_url(): void
    {
        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/invitations/' . $invitation->token, $rendered);
    }

    public function test_to_mail_subject_includes_location_name(): void
    {
        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Research Lab', $mail->subject);
    }

    public function test_to_mail_includes_inviter_name(): void
    {
        $invitation = $this->createInvitation();
        $notification = new LocationMemberInvitationNotification($invitation);

        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Jane Admin', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $invitation = $this->createInvitation(['role' => 'admin']);
        $notification = new LocationMemberInvitationNotification($invitation);

        $data = $notification->toArray($this->user);

        $this->assertEquals('member_invitation', $data['type']);
        $this->assertEquals('Location Invitation', $data['title']);
        $this->assertEquals($invitation->id, $data['invitation_id']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Research Lab', $data['location_name']);
        $this->assertEquals($this->inviter->id, $data['invited_by_id']);
        $this->assertEquals('Jane Admin', $data['invited_by_name']);
        $this->assertEquals('admin', $data['role']);
        $this->assertStringContainsString('Research Lab', $data['message']);
        $this->assertStringContainsString('/locations/invitations/' . $invitation->token, $data['url']);
    }
}
