<?php

namespace App\Http\Controllers;

use App\Models\NotificationPreference;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationPreferenceController extends Controller
{
    /**
     * Get notification type metadata.
     *
     * @return array<string, array<string, string>>
     */
    private function getNotificationTypeMetadata(): array
    {
        return [
            'low_stock_immediate' => [
                'label' => 'Low Stock Alerts (Immediate)',
                'description' => 'Real-time notifications when items first fall below restock threshold',
            ],
            'low_stock_summary' => [
                'label' => 'Low Stock Summary (Weekly)',
                'description' => 'Weekly summary of all items below restock threshold',
            ],
            'transfer_request' => [
                'label' => 'Transfer Requests',
                'description' => 'Notifications for incoming transfer requests requiring approval',
            ],
            'checkout_overdue' => [
                'label' => 'Overdue Checkouts',
                'description' => 'Notifications when checked-out items are past their due date',
            ],
            'access_request' => [
                'label' => 'Access Requests',
                'description' => 'Notifications when users request access to your locations',
            ],
            'trust_request' => [
                'label' => 'Trust Relationship Requests',
                'description' => 'Notifications for new trust relationship requests',
            ],
            'trust_balance_adjustment' => [
                'label' => 'Trust Balance Adjustments',
                'description' => 'Notifications for trust balance adjustment requests',
            ],
            'global_vendor_approval' => [
                'label' => 'Global Vendor Approvals',
                'description' => 'Notifications for global vendor approval requests (System Admins only)',
            ],
            'shopping_list_summary' => [
                'label' => 'Shopping List Summary (Daily)',
                'description' => 'Daily summary of shopping list items needed within 7 days or overdue',
            ],
            'shopping_list_urgent' => [
                'label' => 'Urgent Shopping List Item',
                'description' => 'Immediate notification when a shopping list item is added with less than 7 days until needed',
            ],
            'shopping_list_item_ordered' => [
                'label' => 'Shopping List Items Ordered',
                'description' => 'Notifications when your shopping list items are added to a purchase order',
            ],
            'purchase_order_items_received' => [
                'label' => 'Purchase Order Items Received',
                'description' => 'Notifications when items are received for purchase orders you are subscribed to',
            ],
        ];
    }

    /**
     * Display the user's notification preferences.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $locationId = $request->query('location_id');

        // Get eligible notification types based on user's roles
        // For location-specific view, only show types eligible for that location's role
        // For global view, show all types eligible across all locations
        $eligibleTypes = $locationId
            ? $user->getEligibleNotificationTypesForLocation((int)$locationId)
            : $user->getEligibleNotificationTypes();

        // Get user's locations for the location selector
        $userLocations = $user->locations()
            ->wherePivotNull('suspended_at')
            ->orderBy('name')
            ->get(['locations.id', 'locations.name'])
            ->map(fn($location) => [
                'id' => $location->id,
                'name' => $location->name,
            ]);

        // Get user's existing preferences (global and location-specific)
        $globalPrefs = $user->notificationPreferences()
            ->whereNull('location_id')
            ->get()
            ->keyBy('notification_type');

        $locationPrefs = [];
        if ($locationId) {
            // Validate that user belongs to this location
            if (!$userLocations->contains('id', (int)$locationId)) {
                abort(403, 'You do not have access to this location.');
            }

            $locationPrefs = $user->notificationPreferences()
                ->where('location_id', $locationId)
                ->get()
                ->keyBy('notification_type');
        }

        // Get notification type metadata
        $metadata = $this->getNotificationTypeMetadata();

        // Build available notification types with preferences
        $availableNotifications = [];
        foreach ($eligibleTypes as $type) {
            // For location-specific view, check location preference first, then global
            if ($locationId) {
                $locationPref = $locationPrefs->get($type);
                $globalPref = $globalPrefs->get($type);

                $globalEmailEnabled = $globalPref?->email_enabled ?? true;
                $globalInAppEnabled = $globalPref?->in_app_enabled ?? true;
                $locationEmailEnabled = $locationPref?->email_enabled ?? $globalEmailEnabled;
                $locationInAppEnabled = $locationPref?->in_app_enabled ?? $globalInAppEnabled;

                $hasEmailOverride = $locationPref !== null && $locationEmailEnabled !== $globalEmailEnabled;
                $hasInAppOverride = $locationPref !== null && $locationInAppEnabled !== $globalInAppEnabled;

                $availableNotifications[] = [
                    'type' => $type,
                    'label' => $metadata[$type]['label'] ?? ucwords(str_replace('_', ' ', $type)),
                    'description' => $metadata[$type]['description'] ?? '',
                    'email_enabled' => $locationEmailEnabled,
                    'in_app_enabled' => $locationInAppEnabled,
                    'has_email_override' => $hasEmailOverride,
                    'has_in_app_override' => $hasInAppOverride,
                    'global_email_enabled' => $globalEmailEnabled,
                    'global_in_app_enabled' => $globalInAppEnabled,
                ];

                // Debug logging
                \Log::info("Notification preference for {$type} at location {$locationId}", [
                    'location_pref_exists' => $locationPref !== null,
                    'global_email' => $globalEmailEnabled,
                    'global_in_app' => $globalInAppEnabled,
                    'location_email' => $locationEmailEnabled,
                    'location_in_app' => $locationInAppEnabled,
                    'has_email_override' => $hasEmailOverride,
                    'has_in_app_override' => $hasInAppOverride,
                ]);
            } else {
                // Global preferences view
                $pref = $globalPrefs->get($type);
                $availableNotifications[] = [
                    'type' => $type,
                    'label' => $metadata[$type]['label'] ?? ucwords(str_replace('_', ' ', $type)),
                    'description' => $metadata[$type]['description'] ?? '',
                    'email_enabled' => $pref?->email_enabled ?? true,
                    'in_app_enabled' => $pref?->in_app_enabled ?? true,
                ];
            }
        }

        return Inertia::render('Notifications/Preferences', [
            'availableNotifications' => $availableNotifications,
            'hasEligibleNotifications' => count($availableNotifications) > 0,
            'userLocations' => $userLocations,
            'selectedLocationId' => $locationId ? (int)$locationId : null,
        ]);
    }

    /**
     * Update notification preferences.
     */
    public function update(Request $request)
    {
        $user = $request->user();
        $locationId = $request->input('location_id');

        // If location_id is provided, validate that user belongs to this location
        if ($locationId) {
            $userLocations = $user->locations()
                ->wherePivotNull('suspended_at')
                ->pluck('locations.id');

            if (!$userLocations->contains((int)$locationId)) {
                abort(403, 'You do not have access to this location.');
            }
        }

        // Get eligible notification types based on context
        // For location-specific updates, only allow types eligible for that location's role
        // For global updates, allow all types eligible across all locations
        $eligibleTypes = $locationId
            ? $user->getEligibleNotificationTypesForLocation((int)$locationId)
            : $user->getEligibleNotificationTypes();

        // Build dynamic validation rules based on eligible notification types
        $rules = [
            'preferences' => 'required|array',
            'location_id' => 'nullable|integer|exists:locations,id',
        ];
        foreach ($eligibleTypes as $type) {
            $rules["preferences.{$type}_email"] = 'required|boolean';
            $rules["preferences.{$type}_app"] = 'required|boolean';
        }

        $validated = $request->validate($rules);
        $prefs = $validated['preferences'];

        // For location-specific updates, get global preferences to compare
        $globalPrefs = [];
        if ($locationId) {
            $globalPrefs = $user->notificationPreferences()
                ->whereNull('location_id')
                ->get()
                ->keyBy('notification_type');
        }

        // Update preferences for each eligible notification type
        foreach ($eligibleTypes as $type) {
            // Only update if the user is still eligible for this notification type
            if ($user->canReceiveNotificationType($type)) {
                $emailEnabled = $prefs["{$type}_email"] ?? true;
                $inAppEnabled = $prefs["{$type}_app"] ?? true;

                // For location-specific preferences, check if values differ from global defaults
                if ($locationId) {
                    $globalPref = $globalPrefs->get($type);
                    $globalEmailEnabled = $globalPref?->email_enabled ?? true;
                    $globalInAppEnabled = $globalPref?->in_app_enabled ?? true;

                    // If values match global defaults, delete any existing location-specific preference
                    if ($emailEnabled === $globalEmailEnabled && $inAppEnabled === $globalInAppEnabled) {
                        NotificationPreference::where('user_id', $user->id)
                            ->where('location_id', $locationId)
                            ->where('notification_type', $type)
                            ->delete();
                        continue;
                    }
                }

                // Create or update the preference (global or location-specific override)
                NotificationPreference::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'location_id' => $locationId,
                        'notification_type' => $type,
                    ],
                    [
                        'email_enabled' => $emailEnabled,
                        'in_app_enabled' => $inAppEnabled,
                    ]
                );
            }
        }

        $message = $locationId
            ? 'Location-specific notification preferences updated.'
            : 'Global notification preferences updated.';

        return back()->with('success', $message);
    }

    /**
     * Delete location-specific preferences (reset to global defaults).
     */
    public function destroy(Request $request)
    {
        $user = $request->user();
        $locationId = $request->input('location_id');

        if (!$locationId) {
            abort(400, 'Location ID is required to reset preferences.');
        }

        // Validate that user belongs to this location
        $userLocations = $user->locations()
            ->wherePivotNull('suspended_at')
            ->pluck('locations.id');

        if (!$userLocations->contains((int)$locationId)) {
            abort(403, 'You do not have access to this location.');
        }

        // Delete all location-specific preferences for this user and location
        NotificationPreference::where('user_id', $user->id)
            ->where('location_id', $locationId)
            ->delete();

        return back()->with('success', 'Location-specific preferences reset to global defaults.');
    }
}
