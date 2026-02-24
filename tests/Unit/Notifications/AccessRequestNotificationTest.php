<?php

namespace Tests\Unit\Notifications;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\AccessRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessRequestNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create(['name' => 'Main Lab']);
    }

    // ─── via() ─────────────────────────────────────────────────────────

    public function test_via_returns_both_channels_by_default(): void
    {
        $requester = User::factory()->create();
        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $this->location->id,
            'message' => 'I would like access.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'access_request',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'access_request',
            'in_app_enabled' => true,
            'email_enabled' => false,
        ]);

        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $requester = User::factory()->create(['name' => 'Jane Doe']);
        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $this->location->id,
            'message' => 'Please grant me access.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Access Request', $mail->subject);
        $this->assertStringContainsString('Main Lab', $mail->subject);
    }

    public function test_to_mail_contains_requester_name_and_message(): void
    {
        $requester = User::factory()->create(['name' => 'Jane Doe']);
        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $this->location->id,
            'message' => 'Please grant me access.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Jane Doe', $rendered);
        $this->assertStringContainsString('Please grant me access.', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $this->location->id,
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/access-requests', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $requester = User::factory()->create(['name' => 'John Smith']);
        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $this->location->id,
            'message' => 'Need access for research.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $data = $notification->toArray($this->user);

        $this->assertEquals('access_request', $data['type']);
        $this->assertEquals('New Access Request', $data['title']);
        $this->assertEquals($accessRequest->id, $data['access_request_id']);
        $this->assertEquals($requester->id, $data['user_id']);
        $this->assertEquals('John Smith', $data['user_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertStringContainsString('John Smith', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/access-requests', $data['url']);
    }
}
