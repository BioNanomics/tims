<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPreferenceLocationFilteringTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_preferences_show_all_notification_types_from_all_locations()
    {
        $user = User::factory()->create();
        
        // User is a viewer at Location A
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->users()->attach($user->id, ['role' => 'member']);
        
        // User is an admin at Location B
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->users()->attach($user->id, ['role' => 'admin']);
        
        $user->refresh();
        
        // Access global preferences (no location_id)
        $response = $this->actingAs($user)->get(route('notification-preferences.index'));
        
        $response->assertStatus(200);
        
        $props = $response->viewData('page')['props'];
        $notifications = collect($props['availableNotifications'])->pluck('type')->toArray();
        
        // Should include admin-only notifications because user is admin at Location B
        $this->assertContains('access_request', $notifications, 'Global view should include admin notifications');
        $this->assertContains('trust_request', $notifications, 'Global view should include admin notifications');
        
        // Should include inventory_manager+ notifications
        $this->assertContains('low_stock_immediate', $notifications, 'Global view should include inventory manager notifications');
        
        // Should include member notifications
        $this->assertContains('checkout_overdue', $notifications, 'Global view should include member notifications');
    }

    public function test_location_specific_preferences_only_show_notifications_for_that_location_role()
    {
        $user = User::factory()->create();
        
        // User is a MEMBER at Location A
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->users()->attach($user->id, ['role' => 'member']);
        
        // User is an ADMIN at Location B
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->users()->attach($user->id, ['role' => 'admin']);
        
        $user->refresh();
        
        // Access Location A preferences (where user is only a member)
        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $locationA->id,
        ]));
        
        $response->assertStatus(200);
        
        $props = $response->viewData('page')['props'];
        $notifications = collect($props['availableNotifications'])->pluck('type')->toArray();
        
        // Should NOT include admin-only notifications (user is only a member at Location A)
        $this->assertNotContains('access_request', $notifications, 'Location A view should NOT include admin notifications');
        $this->assertNotContains('trust_request', $notifications, 'Location A view should NOT include admin notifications');
        
        // Should NOT include inventory_manager+ notifications
        $this->assertNotContains('low_stock_immediate', $notifications, 'Location A view should NOT include inventory manager notifications');
        $this->assertNotContains('low_stock_summary', $notifications, 'Location A view should NOT include inventory manager notifications');
        
        // Should include member notifications
        $this->assertContains('checkout_overdue', $notifications, 'Location A view should include member notifications');
        $this->assertContains('shopping_list_item_ordered', $notifications, 'Location A view should include member notifications');
    }

    public function test_location_specific_preferences_show_admin_notifications_for_admin_role()
    {
        $user = User::factory()->create();
        
        // User is a MEMBER at Location A
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->users()->attach($user->id, ['role' => 'member']);
        
        // User is an ADMIN at Location B
        $locationB = Location::factory()->create(['name' => 'Location B']);
        $locationB->users()->attach($user->id, ['role' => 'admin']);
        
        $user->refresh();
        
        // Access Location B preferences (where user is an admin)
        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $locationB->id,
        ]));
        
        $response->assertStatus(200);
        
        $props = $response->viewData('page')['props'];
        $notifications = collect($props['availableNotifications'])->pluck('type')->toArray();
        
        // Should include admin-only notifications
        $this->assertContains('access_request', $notifications, 'Location B view should include admin notifications');
        $this->assertContains('trust_request', $notifications, 'Location B view should include admin notifications');
        
        // Should include inventory_manager+ notifications (admin has all inventory_manager permissions)
        $this->assertContains('low_stock_immediate', $notifications, 'Location B view should include inventory manager notifications');
        $this->assertContains('low_stock_summary', $notifications, 'Location B view should include inventory manager notifications');
        
        // Should include member notifications
        $this->assertContains('checkout_overdue', $notifications, 'Location B view should include member notifications');
    }

    public function test_location_specific_preferences_show_inventory_manager_notifications()
    {
        $user = User::factory()->create();
        
        // User is an INVENTORY_MANAGER at Location A
        $locationA = Location::factory()->create(['name' => 'Location A']);
        $locationA->users()->attach($user->id, ['role' => 'inventory_manager']);
        
        $user->refresh();
        
        // Access Location A preferences
        $response = $this->actingAs($user)->get(route('notification-preferences.index', [
            'location_id' => $locationA->id,
        ]));
        
        $response->assertStatus(200);
        
        $props = $response->viewData('page')['props'];
        $notifications = collect($props['availableNotifications'])->pluck('type')->toArray();
        
        // Should include inventory_manager+ notifications
        $this->assertContains('low_stock_immediate', $notifications);
        $this->assertContains('low_stock_summary', $notifications);
        $this->assertContains('shopping_list_summary', $notifications);
        $this->assertContains('shopping_list_urgent', $notifications);
        $this->assertContains('transfer_request', $notifications);
        $this->assertContains('trust_balance_adjustment', $notifications);
        
        // Should NOT include admin-only notifications
        $this->assertNotContains('access_request', $notifications);
        $this->assertNotContains('trust_request', $notifications);
    }
}

