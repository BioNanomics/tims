<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_should_notify_defaults_to_true_when_no_preference_exists(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(NotificationPreference::shouldNotify($user, 'some_type'));
    }

    public function test_should_notify_uses_location_specific_preference(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'transfer',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $this->assertFalse(NotificationPreference::shouldNotify($user, 'transfer', $location, 'in_app'));
        $this->assertTrue(NotificationPreference::shouldNotify($user, 'transfer', $location, 'email'));
    }

    public function test_should_notify_falls_back_to_global_preference(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'transfer',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        $this->assertFalse(NotificationPreference::shouldNotify($user, 'transfer', $location, 'in_app'));
        $this->assertFalse(NotificationPreference::shouldNotify($user, 'transfer', $location, 'email'));
    }

    public function test_should_notify_location_preference_overrides_global(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        // Global preference: disabled
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'transfer',
            'in_app_enabled' => false,
            'email_enabled' => false,
        ]);

        // Location-specific preference: enabled
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'transfer',
            'in_app_enabled' => true,
            'email_enabled' => true,
        ]);

        $this->assertTrue(NotificationPreference::shouldNotify($user, 'transfer', $location, 'in_app'));
        $this->assertTrue(NotificationPreference::shouldNotify($user, 'transfer', $location, 'email'));
    }

    public function test_should_notify_without_location_uses_global_preference(): void
    {
        $user = User::factory()->create();

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'transfer',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        $this->assertFalse(NotificationPreference::shouldNotify($user, 'transfer', null, 'in_app'));
        $this->assertTrue(NotificationPreference::shouldNotify($user, 'transfer', null, 'email'));
    }

    public function test_should_notify_defaults_to_in_app_channel(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'transfer',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);

        // Default channel is 'in_app'
        $this->assertFalse(NotificationPreference::shouldNotify($user, 'transfer', $location));
    }

    public function test_user_relationship(): void
    {
        $user = User::factory()->create();

        $pref = NotificationPreference::create([
            'user_id' => $user->id,
            'notification_type' => 'transfer',
            'in_app_enabled' => true,
            'email_enabled' => true,
        ]);

        $this->assertInstanceOf(User::class, $pref->user);
        $this->assertEquals($user->id, $pref->user->id);
    }

    public function test_location_relationship(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();

        $pref = NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'transfer',
            'in_app_enabled' => true,
            'email_enabled' => true,
        ]);

        $this->assertInstanceOf(Location::class, $pref->location);
        $this->assertEquals($location->id, $pref->location->id);
    }
}
