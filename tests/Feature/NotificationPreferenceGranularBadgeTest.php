<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPreferenceGranularBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_override_only_shows_email_badge()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Create global preference (both enabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => true,
            'in_app_enabled' => true,
        ]);

        // Create location-specific preference with email disabled, in-app enabled
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => true,
        ]);

        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $response->assertStatus(200);

        $props = $response->viewData('page')['props'];
        $notifications = $props['availableNotifications'];

        $lowStock = collect($notifications)->firstWhere('type', 'low_stock_immediate');

        $this->assertNotNull($lowStock);
        $this->assertTrue($lowStock['has_email_override'], 'Email should have override badge');
        $this->assertFalse($lowStock['has_in_app_override'], 'In-app should NOT have override badge');
        $this->assertFalse($lowStock['email_enabled'], 'Email should be disabled');
        $this->assertTrue($lowStock['in_app_enabled'], 'In-app should be enabled');
    }

    public function test_in_app_override_only_shows_in_app_badge()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Create global preference (both enabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => true,
            'in_app_enabled' => true,
        ]);

        // Create location-specific preference with email enabled, in-app disabled
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => true,
            'in_app_enabled' => false,
        ]);

        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $response->assertStatus(200);

        $props = $response->viewData('page')['props'];
        $notifications = $props['availableNotifications'];

        $lowStock = collect($notifications)->firstWhere('type', 'low_stock_immediate');

        $this->assertNotNull($lowStock);
        $this->assertFalse($lowStock['has_email_override'], 'Email should NOT have override badge');
        $this->assertTrue($lowStock['has_in_app_override'], 'In-app should have override badge');
        $this->assertTrue($lowStock['email_enabled'], 'Email should be enabled');
        $this->assertFalse($lowStock['in_app_enabled'], 'In-app should be disabled');
    }

    public function test_both_channels_override_shows_both_badges()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Create global preference (both enabled)
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => null,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => true,
            'in_app_enabled' => true,
        ]);

        // Create location-specific preference with both disabled
        NotificationPreference::create([
            'user_id' => $user->id,
            'location_id' => $location->id,
            'notification_type' => 'low_stock_immediate',
            'email_enabled' => false,
            'in_app_enabled' => false,
        ]);

        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $response->assertStatus(200);

        $props = $response->viewData('page')['props'];
        $notifications = $props['availableNotifications'];

        $lowStock = collect($notifications)->firstWhere('type', 'low_stock_immediate');

        $this->assertNotNull($lowStock);
        $this->assertTrue($lowStock['has_email_override'], 'Email should have override badge');
        $this->assertTrue($lowStock['has_in_app_override'], 'In-app should have override badge');
        $this->assertFalse($lowStock['email_enabled'], 'Email should be disabled');
        $this->assertFalse($lowStock['in_app_enabled'], 'In-app should be disabled');
    }

    public function test_no_override_shows_no_badges()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // No location-specific preference created

        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $response->assertStatus(200);

        $props = $response->viewData('page')['props'];
        $notifications = $props['availableNotifications'];

        $lowStock = collect($notifications)->firstWhere('type', 'low_stock_immediate');

        $this->assertNotNull($lowStock);
        $this->assertFalse($lowStock['has_email_override'] ?? false, 'Email should NOT have override badge');
        $this->assertFalse($lowStock['has_in_app_override'] ?? false, 'In-app should NOT have override badge');
    }

    public function test_updating_preferences_creates_override_and_shows_badge()
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->users()->attach($user->id, ['role' => 'admin']);

        // Initially no location-specific preferences
        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $props = $response->viewData('page')['props'];
        $lowStock = collect($props['availableNotifications'])->firstWhere('type', 'low_stock_immediate');
        $this->assertFalse($lowStock['has_email_override'] ?? false, 'Should not have override initially');

        // Update preferences to disable email for low_stock_immediate
        $response = $this->actingAs($user)->patch(route('notification-preferences.update'), [
            'location_id' => $location->id,
            'preferences' => [
                'low_stock_immediate_email' => false,
                'low_stock_immediate_app' => true,
                'low_stock_summary_email' => true,
                'low_stock_summary_app' => true,
                'transfer_request_email' => true,
                'transfer_request_app' => true,
                'transfer_approved_email' => true,
                'transfer_approved_app' => true,
                'transfer_rejected_email' => true,
                'transfer_rejected_app' => true,
                'checkout_overdue_email' => true,
                'checkout_overdue_app' => true,
                'shopping_list_item_ordered_email' => true,
                'shopping_list_item_ordered_app' => true,
                'purchase_order_items_received_email' => true,
                'purchase_order_items_received_app' => true,
                'access_request_email' => true,
                'access_request_app' => true,
                'trust_request_email' => true,
                'trust_request_app' => true,
                'trust_balance_adjustment_email' => true,
                'trust_balance_adjustment_app' => true,
            ],
        ]);

        $response->assertRedirect();

        // Reload the page to see updated badges
        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $location->id,
        ]));

        $props = $response->viewData('page')['props'];
        $lowStock = collect($props['availableNotifications'])->firstWhere('type', 'low_stock_immediate');

        $this->assertTrue($lowStock['has_email_override'], 'Email should have override badge after update');
        $this->assertFalse($lowStock['has_in_app_override'], 'In-app should NOT have override badge');
        $this->assertFalse($lowStock['email_enabled'], 'Email should be disabled');
        $this->assertTrue($lowStock['in_app_enabled'], 'In-app should be enabled');
    }
}

