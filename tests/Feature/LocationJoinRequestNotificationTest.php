<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\LocationPendingJoin;
use App\Models\User;
use App\Notifications\LocationJoinRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LocationJoinRequestNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_admins_receive_notification_when_join_request_is_created(): void
    {
        Notification::fake();

        // Create location with owner, admin, and manager
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $member = User::factory()->create();
        $requester = User::factory()->create();

        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');
        $location->addUser($admin, 'admin');
        $location->addUser($manager, 'inventory_manager');
        $location->addUser($member, 'member');

        // Create a join token
        $joinToken = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $owner->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        // Requester uses the join link
        $response = $this->actingAs($requester)->post(route('locations.join', $joinToken->token));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success');

        // Verify notification was sent to owner, admin, and manager
        Notification::assertSentTo($owner, LocationJoinRequestNotification::class);
        Notification::assertSentTo($admin, LocationJoinRequestNotification::class);
        Notification::assertSentTo($manager, LocationJoinRequestNotification::class);

        // Verify notification was NOT sent to regular member
        Notification::assertNotSentTo($member, LocationJoinRequestNotification::class);

        // Verify notification was NOT sent to the requester
        Notification::assertNotSentTo($requester, LocationJoinRequestNotification::class);
    }

    public function test_join_request_notification_contains_correct_data(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create(['name' => 'John Doe']);
        $location = Location::factory()->create(['name' => 'Test Location']);
        $location->addUser($owner, 'owner');

        $pendingJoin = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'join_link_request',
            'user_id' => $requester->id,
            'email' => $requester->email,
            'role' => 'admin',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $array = $notification->toArray($owner);

        $this->assertEquals('join_request', $array['type']);
        $this->assertEquals('New Join Request', $array['title']);
        $this->assertEquals($pendingJoin->id, $array['pending_join_id']);
        $this->assertEquals($requester->id, $array['user_id']);
        $this->assertEquals('John Doe', $array['user_name']);
        $this->assertEquals($location->id, $array['location_id']);
        $this->assertEquals('Test Location', $array['location_name']);
        $this->assertEquals('admin', $array['role']);
        $this->assertEquals('Admin', $array['role_label']);
        $this->assertStringContainsString('John Doe', $array['message']);
        $this->assertStringContainsString('Admin', $array['message']);
        $this->assertStringContainsString('/locations/' . $location->id . '/users', $array['url']);
    }

    public function test_join_request_notification_mail_contains_location_name(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create(['name' => 'Jane Smith']);
        $location = Location::factory()->create(['name' => 'Engineering Lab']);
        $location->addUser($owner, 'owner');

        $pendingJoin = LocationPendingJoin::create([
            'location_id' => $location->id,
            'type' => 'join_link_request',
            'user_id' => $requester->id,
            'email' => $requester->email,
            'role' => 'inventory_manager',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);

        $notification = new LocationJoinRequestNotification($pendingJoin);
        $mail = $notification->toMail($owner);

        $this->assertStringContainsString('Engineering Lab', $mail->subject);
        $this->assertStringContainsString('Jane Smith', $mail->introLines[0]);
        $this->assertStringContainsString('Engineering Lab', $mail->introLines[0]);
        $this->assertStringContainsString('Inventory Manager', $mail->introLines[0]);
    }

    public function test_pending_join_request_is_created_when_using_join_link(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');

        $joinToken = LocationJoinToken::create([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $owner->id,
            'expires_at' => now()->addDays(7),
            'default_role' => 'member',
            'is_active' => true,
        ]);

        $this->actingAs($requester)->post(route('locations.join', $joinToken->token));

        $this->assertDatabaseHas('location_pending_joins', [
            'location_id' => $location->id,
            'user_id' => $requester->id,
            'type' => 'join_link_request',
            'status' => 'pending',
            'role' => 'member',
        ]);
    }
}

