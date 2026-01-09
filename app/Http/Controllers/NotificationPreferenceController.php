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
            'low_stock' => [
                'label' => 'Low Stock Alerts',
                'description' => 'Notifications when items fall below restock threshold',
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
        ];
    }

    /**
     * Display the user's notification preferences.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Get eligible notification types based on user's roles
        $eligibleTypes = $user->getEligibleNotificationTypes();

        // Get user's existing preferences
        $userPrefs = $user->notificationPreferences()
            ->whereNull('location_id')
            ->get()
            ->keyBy('notification_type');

        // Get notification type metadata
        $metadata = $this->getNotificationTypeMetadata();

        // Build available notification types with preferences
        $availableNotifications = [];
        foreach ($eligibleTypes as $type) {
            $pref = $userPrefs->get($type);
            $availableNotifications[] = [
                'type' => $type,
                'label' => $metadata[$type]['label'] ?? ucwords(str_replace('_', ' ', $type)),
                'description' => $metadata[$type]['description'] ?? '',
                'email_enabled' => $pref?->email_enabled ?? true,
                'in_app_enabled' => $pref?->in_app_enabled ?? true,
            ];
        }

        return Inertia::render('Notifications/Preferences', [
            'availableNotifications' => $availableNotifications,
            'hasEligibleNotifications' => count($availableNotifications) > 0,
        ]);
    }

    /**
     * Update notification preferences.
     */
    public function update(Request $request)
    {
        $user = $request->user();
        $eligibleTypes = $user->getEligibleNotificationTypes();

        // Build dynamic validation rules based on eligible notification types
        $rules = ['preferences' => 'required|array'];
        foreach ($eligibleTypes as $type) {
            $rules["preferences.{$type}_email"] = 'required|boolean';
            $rules["preferences.{$type}_app"] = 'required|boolean';
        }

        $validated = $request->validate($rules);
        $prefs = $validated['preferences'];

        // Update preferences for each eligible notification type
        foreach ($eligibleTypes as $type) {
            // Only update if the user is still eligible for this notification type
            if ($user->canReceiveNotificationType($type)) {
                NotificationPreference::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'location_id' => null,
                        'notification_type' => $type,
                    ],
                    [
                        'email_enabled' => $prefs["{$type}_email"] ?? true,
                        'in_app_enabled' => $prefs["{$type}_app"] ?? true,
                    ]
                );
            }
        }

        return back()->with('success', 'Notification preferences updated.');
    }
}
