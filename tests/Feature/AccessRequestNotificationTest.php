<?php

namespace Tests\Feature;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\User;
use App\Notifications\AccessRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AccessRequestNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_admins_receive_notification_when_access_request_is_created(): void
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

        // Requester submits an access request
        $response = $this->actingAs($requester)->post(route('locations.access-requests.store', $location), [
            'message' => 'Please let me join!',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        // Verify notification was sent to owner, admin, and manager
        Notification::assertSentTo($owner, AccessRequestNotification::class);
        Notification::assertSentTo($admin, AccessRequestNotification::class);
        Notification::assertSentTo($manager, AccessRequestNotification::class);

        // Verify notification was NOT sent to regular member
        Notification::assertNotSentTo($member, AccessRequestNotification::class);

        // Verify notification was NOT sent to the requester
        Notification::assertNotSentTo($requester, AccessRequestNotification::class);
    }

    public function test_access_request_notification_contains_correct_data(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create(['name' => 'John Doe']);
        $location = Location::factory()->create(['name' => 'Test Location']);
        $location->addUser($owner, 'owner');

        $accessRequest = AccessRequest::create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'message' => 'I would like to join this location.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $array = $notification->toArray($owner);

        $this->assertEquals('access_request', $array['type']);
        $this->assertEquals('New Access Request', $array['title']);
        $this->assertEquals($accessRequest->id, $array['access_request_id']);
        $this->assertEquals($requester->id, $array['user_id']);
        $this->assertEquals('John Doe', $array['user_name']);
        $this->assertEquals($location->id, $array['location_id']);
        $this->assertEquals('Test Location', $array['location_name']);
        $this->assertStringContainsString('John Doe', $array['message']);
        $this->assertStringContainsString('/locations/' . $location->id . '/access-requests', $array['url']);
    }

    public function test_access_request_notification_mail_contains_location_name(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create(['name' => 'Jane Smith']);
        $location = Location::factory()->create(['name' => 'Engineering Lab']);
        $location->addUser($owner, 'owner');

        $accessRequest = AccessRequest::create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'message' => 'Please grant me access.',
        ]);

        $notification = new AccessRequestNotification($accessRequest);
        $mail = $notification->toMail($owner);

        $this->assertStringContainsString('Engineering Lab', $mail->subject);
        $this->assertStringContainsString('Jane Smith', $mail->introLines[0]);
        $this->assertStringContainsString('Engineering Lab', $mail->introLines[0]);
    }

    public function test_access_request_is_created_when_requesting_access(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');

        $this->actingAs($requester)->post(route('locations.access-requests.store', $location), [
            'message' => 'Please let me join!',
        ]);

        $this->assertDatabaseHas('access_requests', [
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
            'message' => 'Please let me join!',
        ]);
    }

    public function test_cannot_submit_duplicate_access_request(): void
    {
        $owner = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');

        // First request
        $this->actingAs($requester)->post(route('locations.access-requests.store', $location), [
            'message' => 'Please let me join!',
        ]);

        // Second request should fail
        $response = $this->actingAs($requester)->post(route('locations.access-requests.store', $location), [
            'message' => 'Please let me join again!',
        ]);

        $response->assertSessionHasErrors('location');
    }

    public function test_cannot_request_access_if_already_member(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($owner, 'owner');
        $location->addUser($member, 'member');

        $response = $this->actingAs($member)->post(route('locations.access-requests.store', $location), [
            'message' => 'Please let me join!',
        ]);

        $response->assertSessionHasErrors('location');
    }
}

