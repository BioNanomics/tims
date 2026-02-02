<?php

namespace Tests\Debug;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Models\User;
use App\Notifications\TransferApprovedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Debug test to investigate why TransferApprovedNotification is being sent
 * when the user has explicitly disabled it globally.
 */
class TestTransferApprovedNotificationWithDisabledPreference extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_approved_notification_respects_global_disabled_preference()
    {
        echo "\n\n=== STARTING DEBUG TEST ===\n\n";

        // Create a test user
        $user = User::factory()->create([
            'name' => 'Test Manager',
            'email' => 'test.manager@example.com',
        ]);
        echo "✓ Created test user: {$user->email} (ID: {$user->id})\n";

        // Create source and destination locations
        $sourceLocation = Location::factory()->create(['name' => 'Source Lab']);
        $destLocation = Location::factory()->create(['name' => 'Destination Lab']);
        echo "✓ Created source location: {$sourceLocation->name} (ID: {$sourceLocation->id})\n";
        echo "✓ Created destination location: {$destLocation->name} (ID: {$destLocation->id})\n";

        // Attach user as admin to source location
        $sourceLocation->users()->attach($user->id, ['role' => 'admin']);
        echo "✓ Attached user as admin to source location\n";

        // Create a GLOBAL preference to DISABLE both email and in-app notifications
        $preference = NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null, // Global preference
            'notification_type' => 'transfer_approved',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);
        echo "✓ Created GLOBAL preference to DISABLE transfer_approved notifications\n";
        echo "  - User ID: {$preference->user_id}\n";
        echo "  - Location ID: " . ($preference->location_id ?? 'NULL (global)') . "\n";
        echo "  - Email enabled: " . ($preference->email_enabled ? 'true' : 'false') . "\n";
        echo "  - In-app enabled: " . ($preference->in_app_enabled ? 'true' : 'false') . "\n";

        // Verify the preference was saved correctly
        $savedPreference = NotificationPreference::where('user_id', $user->id)
            ->whereNull('location_id')
            ->where('notification_type', 'transfer_approved')
            ->first();
        
        $this->assertNotNull($savedPreference, 'Preference should exist in database');
        $this->assertFalse($savedPreference->email_enabled, 'Email should be disabled');
        $this->assertFalse($savedPreference->in_app_enabled, 'In-app should be disabled');
        echo "✓ Verified preference exists in database with correct values\n";

        // Create an approved transfer
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'approved',
            'quantity_requested' => 10,
            'quantity_approved' => 10,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
        ]);
        echo "✓ Created approved transfer (ID: {$transfer->id})\n";

        // Test the shouldNotify method directly
        echo "\n--- Testing NotificationPreference::shouldNotify() directly ---\n";
        $shouldNotifyInApp = NotificationPreference::shouldNotify($user, 'transfer_approved', $sourceLocation, 'in_app');
        $shouldNotifyEmail = NotificationPreference::shouldNotify($user, 'transfer_approved', $sourceLocation, 'email');
        echo "Should notify (in-app): " . ($shouldNotifyInApp ? 'YES' : 'NO') . "\n";
        echo "Should notify (email): " . ($shouldNotifyEmail ? 'YES' : 'NO') . "\n";

        $this->assertFalse($shouldNotifyInApp, 'Should NOT notify via in-app when disabled');
        $this->assertFalse($shouldNotifyEmail, 'Should NOT notify via email when disabled');

        // Test the notification's via() method directly
        echo "\n--- Testing TransferApprovedNotification::via() directly ---\n";
        $notification = new TransferApprovedNotification($transfer);
        $channels = $notification->via($user);
        echo "Channels returned: " . (empty($channels) ? 'NONE (empty array)' : implode(', ', $channels)) . "\n";
        echo "Channels count: " . count($channels) . "\n";

        $this->assertEmpty($channels, 'Channels array should be empty when both preferences are disabled');

        // Now test with Laravel's notification system (fake)
        echo "\n--- Testing with Laravel Notification Facade (faked) ---\n";
        Notification::fake();
        
        $user->notify(new TransferApprovedNotification($transfer));
        echo "✓ Sent notification via \$user->notify()\n";

        // Check if notification was sent
        Notification::assertSentTo($user, TransferApprovedNotification::class, function ($notification, $channels) use ($user, $transfer) {
            echo "Notification was sent to user {$user->id}\n";
            echo "Channels used: " . implode(', ', $channels) . "\n";
            return true;
        });

        echo "\n=== TEST COMPLETED ===\n\n";
    }

    public function test_transfer_approved_notification_with_no_preference_defaults_to_enabled()
    {
        echo "\n\n=== TESTING DEFAULT BEHAVIOR (NO PREFERENCE) ===\n\n";

        // Create a test user WITHOUT any preferences
        $user = User::factory()->create([
            'name' => 'Test Manager No Prefs',
            'email' => 'no.prefs@example.com',
        ]);
        echo "✓ Created test user: {$user->email} (ID: {$user->id})\n";

        // Create locations
        $sourceLocation = Location::factory()->create(['name' => 'Source Lab 2']);
        $destLocation = Location::factory()->create(['name' => 'Destination Lab 2']);

        // Create transfer
        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'approved',
        ]);

        // Test shouldNotify - should default to true
        $shouldNotifyEmail = NotificationPreference::shouldNotify($user, 'transfer_approved', $sourceLocation, 'email');
        echo "Should notify (email) with NO preference: " . ($shouldNotifyEmail ? 'YES (default)' : 'NO') . "\n";

        $this->assertTrue($shouldNotifyEmail, 'Should default to enabled when no preference exists');

        echo "\n=== TEST COMPLETED ===\n\n";
    }
}

