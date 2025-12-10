<?php

namespace App\Http\Controllers;

use App\Models\NotificationPreference;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationPreferenceController extends Controller
{
    /**
     * Display the user's notification preferences.
     */
    public function index(Request $request): Response
    {
        $userPrefs = $request->user()
            ->notificationPreferences()
            ->whereNull('location_id')
            ->get()
            ->keyBy('notification_type');

        // Build preferences object with defaults
        $preferences = [
            'low_stock_email' => $userPrefs->get('low_stock')?->email_enabled ?? true,
            'low_stock_app' => $userPrefs->get('low_stock')?->in_app_enabled ?? true,
            'transfer_request_email' => $userPrefs->get('transfer_request')?->email_enabled ?? true,
            'transfer_request_app' => $userPrefs->get('transfer_request')?->in_app_enabled ?? true,
            'checkout_overdue_email' => $userPrefs->get('checkout_overdue')?->email_enabled ?? true,
            'checkout_overdue_app' => $userPrefs->get('checkout_overdue')?->in_app_enabled ?? true,
        ];

        return Inertia::render('Notifications/Preferences', [
            'preferences' => $preferences,
        ]);
    }

    /**
     * Update notification preferences.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'preferences' => 'required|array',
            'preferences.low_stock_email' => 'required|boolean',
            'preferences.low_stock_app' => 'required|boolean',
            'preferences.transfer_request_email' => 'required|boolean',
            'preferences.transfer_request_app' => 'required|boolean',
            'preferences.checkout_overdue_email' => 'required|boolean',
            'preferences.checkout_overdue_app' => 'required|boolean',
        ]);

        $prefs = $validated['preferences'];
        $userId = $request->user()->id;

        // Update low_stock preferences
        NotificationPreference::updateOrCreate(
            ['user_id' => $userId, 'location_id' => null, 'notification_type' => 'low_stock'],
            ['email_enabled' => $prefs['low_stock_email'], 'in_app_enabled' => $prefs['low_stock_app']]
        );

        // Update transfer_request preferences
        NotificationPreference::updateOrCreate(
            ['user_id' => $userId, 'location_id' => null, 'notification_type' => 'transfer_request'],
            ['email_enabled' => $prefs['transfer_request_email'], 'in_app_enabled' => $prefs['transfer_request_app']]
        );

        // Update checkout_overdue preferences
        NotificationPreference::updateOrCreate(
            ['user_id' => $userId, 'location_id' => null, 'notification_type' => 'checkout_overdue'],
            ['email_enabled' => $prefs['checkout_overdue_email'], 'in_app_enabled' => $prefs['checkout_overdue_app']]
        );

        return back()->with('success', 'Notification preferences updated.');
    }
}
