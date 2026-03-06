<?php

namespace App\Services;

use App\Models\Location;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /**
     * Send a notification to all admin and inventory_manager users at the given location.
     *
     * Queries users with the 'admin' or 'inventory_manager' role on the location,
     * dispatches the notification to each, and logs any failures without interrupting
     * delivery to the remaining recipients.
     *
     * @param  Location  $location  The location whose managers should be notified
     * @param  mixed  $notification  A notification instance (implements Illuminate\Notifications\Notification)
     */
    public static function notifyLocationManagers(Location $location, $notification): void
    {
        $managers = $location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        foreach ($managers as $manager) {
            try {
                $manager->notify($notification);
            } catch (\Throwable $e) {
                Log::channel('notifications')->error('Failed to send notification', [
                    'user_id' => $manager->id,
                    'notification' => get_class($notification),
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }
}
