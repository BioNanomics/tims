<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Notifications\LowStockBatchNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Sends one combined low-stock alert for many items after a bulk operation (inventory
 * count, bulk import), instead of one alert per item. Uses the same per-threshold
 * "low-stock episode" tracking as Item::checkAndNotifyLowStock(), so an item already
 * reported isn't reported again until it's restocked.
 */
class LowStockBatchNotifier
{
    /**
     * @param  array<int, int>  $itemIds
     * @param  string  $context  e.g. "inventory count"
     */
    public function notify(Location $location, array $itemIds, string $context, ?User $actor = null): void
    {
        $items = Item::query()
            ->where('location_id', $location->id)
            ->whereIn('id', $itemIds)
            ->orderBy('name')
            ->get();

        $entries = [];
        $sent = [];

        foreach ($items as $item) {
            $alerts = $item->dueLowStockAlerts();

            if ($alerts['item_wide']) {
                $entries[] = [
                    'item_id' => $item->id,
                    'item_name' => $item->name,
                    'sku' => $item->sku,
                    'storage_location_id' => null,
                    'storage_location_path' => null,
                    'quantity' => $item->spare_quantity,
                    'restock_threshold' => $item->restock_threshold,
                ];
            }

            foreach ($alerts['locations'] as $storageLocation) {
                $entries[] = [
                    'item_id' => $item->id,
                    'item_name' => $item->name,
                    'sku' => $item->sku,
                    'storage_location_id' => $storageLocation->id,
                    'storage_location_path' => $storageLocation->path,
                    'quantity' => $item->lowStockQuantityAt($storageLocation),
                    'restock_threshold' => (int) $storageLocation->pivot->restock_threshold,
                ];
            }

            if ($alerts['item_wide'] || $alerts['locations']->isNotEmpty()) {
                $sent[] = [$item, $alerts];
            }
        }

        if (empty($entries)) {
            return;
        }

        $recipients = $location->users()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new LowStockBatchNotification($location->id, $entries, $context, $actor?->name));

        foreach ($sent as [$item, $alerts]) {
            $item->markLowStockAlertsSent($alerts);
        }

        Log::channel('notifications')->info('Batched low stock notification sent', [
            'location_id' => $location->id,
            'context' => $context,
            'entries_count' => count($entries),
            'recipients_count' => $recipients->count(),
        ]);
    }
}
