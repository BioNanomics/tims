<?php

namespace Tests\Unit\Notifications;

use App\Models\Location;
use App\Models\LocationPendingJoin;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\LocationJoinRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationJoinRequestNotificationTest extends TestCase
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
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'user_id' => $requester->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $channels = $notification->via($this->user);

        $this->assertContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    public function test_via_respects_disabled_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'join_request',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $channels = $notification->via($this->user);

        $this->assertEmpty($channels);
    }

    public function test_via_respects_partial_preference(): void
    {
        NotificationPreference::create([
            'user_id' => $this->user->id,
            'location_id' => $this->location->id,
            'notification_type' => 'join_request',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $channels = $notification->via($this->user);

        $this->assertNotContains('database', $channels);
        $this->assertContains('mail', $channels);
    }

    // ─── toMail() ──────────────────────────────────────────────────────

    public function test_to_mail_contains_correct_subject(): void
    {
        $requester = User::factory()->create(['name' => 'Alex Johnson']);
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'user_id' => $requester->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $mail = $notification->toMail($this->user);

        $this->assertStringContainsString('Join Request', $mail->subject);
        $this->assertStringContainsString('Main Lab', $mail->subject);
    }

    public function test_to_mail_contains_requester_and_role(): void
    {
        $requester = User::factory()->create(['name' => 'Alex Johnson']);
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'user_id' => $requester->id,
            'role' => 'inventory_manager',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Alex Johnson', $rendered);
        $this->assertStringContainsString('Inventory Manager', $rendered);
    }

    public function test_to_mail_contains_admin_role_label(): void
    {
        $requester = User::factory()->create(['name' => 'Admin User']);
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'user_id' => $requester->id,
            'role' => 'admin',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('Admin', $rendered);
    }

    public function test_to_mail_contains_action_url(): void
    {
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $mail = $notification->toMail($this->user);
        $rendered = $mail->render();

        $this->assertStringContainsString('/locations/' . $this->location->id . '/users', $rendered);
    }

    // ─── toArray() ─────────────────────────────────────────────────────

    public function test_to_array_returns_correct_structure(): void
    {
        $requester = User::factory()->create(['name' => 'Sam Wilson']);
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'user_id' => $requester->id,
            'role' => 'member',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $data = $notification->toArray($this->user);

        $this->assertEquals('join_request', $data['type']);
        $this->assertEquals('New Join Request', $data['title']);
        $this->assertEquals($pendingJoin->id, $data['pending_join_id']);
        $this->assertEquals($requester->id, $data['user_id']);
        $this->assertEquals('Sam Wilson', $data['user_name']);
        $this->assertEquals($this->location->id, $data['location_id']);
        $this->assertEquals('Main Lab', $data['location_name']);
        $this->assertEquals('member', $data['role']);
        $this->assertEquals('Member', $data['role_label']);
        $this->assertStringContainsString('Sam Wilson', $data['message']);
        $this->assertStringContainsString('Member', $data['message']);
        $this->assertStringContainsString('/locations/' . $this->location->id . '/users', $data['url']);
    }

    public function test_to_array_maps_inventory_manager_role_label(): void
    {
        $pendingJoin = LocationPendingJoin::factory()->create([
            'location_id' => $this->location->id,
            'role' => 'inventory_manager',
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $data = $notification->toArray($this->user);

        $this->assertEquals('inventory_manager', $data['role']);
        $this->assertEquals('Inventory Manager', $data['role_label']);
    }
}
