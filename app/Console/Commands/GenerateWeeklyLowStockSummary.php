<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\Location;
use App\Notifications\WeeklyLowStockSummaryNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class GenerateWeeklyLowStockSummary extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:generate-weekly-low-stock-summary';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate weekly low stock summary notifications grouped by location';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Generating weekly low stock summaries...');

        $totalNotifications = 0;
        $locationsProcessed = 0;
        $totalItems = 0;

        // Process locations in chunks to avoid loading all data into memory at once
        // This prevents memory leaks when dealing with large datasets
        Location::chunk(50, function ($locations) use (&$totalNotifications, &$locationsProcessed, &$totalItems) {
            foreach ($locations as $location) {
                try {
                    // Find low stock items for this location only
                    // Same rule as the immediate alert and the inventory list's low-stock
                    // filter (see Item::scopeLowStock()).
                    $lowStockItems = $location->items()
                        ->lowStock()
                        ->get();

                    if ($lowStockItems->isEmpty()) {
                        continue;
                    }

                    $totalItems += $lowStockItems->count();

                    // Get all managers and admins for the location
                    $recipients = $location->users()
                        ->wherePivotIn('role', ['admin', 'inventory_manager'])
                        ->get();

                    if ($recipients->isEmpty()) {
                        $this->warn("No managers/admins found for location: {$location->name}");
                        continue;
                    }

                    // Send summary notification to all managers and admins
                    // Pass only IDs to reduce memory usage in queue
                    Notification::send($recipients, new WeeklyLowStockSummaryNotification(
                        $location->id,
                        $lowStockItems->pluck('id')->toArray()
                    ));

                    $totalNotifications += $recipients->count();
                    $locationsProcessed++;

                    $this->line(sprintf(
                        "Sent summary for %s: %d items to %d users",
                        $location->name,
                        $lowStockItems->count(),
                        $recipients->count()
                    ));

                    // Log the notification
                    \Log::channel('notifications')->info('Weekly low stock summary sent', [
                        'location_id' => $location->id,
                        'location_name' => $location->name,
                        'items_count' => $lowStockItems->count(),
                        'recipients_count' => $recipients->count(),
                        'items' => $lowStockItems->map(fn($item) => [
                            'id' => $item->id,
                            'name' => $item->name,
                            'sku' => $item->sku,
                            'quantity_on_hand' => $item->quantity_on_hand,
                            'restock_threshold' => $item->restock_threshold,
                        ])->toArray(),
                    ]);

                    // Explicitly unset to help garbage collection
                    unset($lowStockItems, $recipients);
                } catch (\Throwable $e) {
                    // Log the error but continue processing other locations
                    \Log::channel('notifications')->error('Failed to send weekly low stock summary', [
                        'location_id' => $location->id,
                        'location_name' => $location->name,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    $this->error("Failed to send summary for location {$location->name}: {$e->getMessage()}");
                }
            }
        });

        if ($totalItems === 0) {
            $this->info('No low stock items found.');
            return 0;
        }

        $this->info(sprintf(
            "Successfully sent %d notifications for %d locations with %d low stock items.",
            $totalNotifications,
            $locationsProcessed,
            $totalItems
        ));

        return 0;
    }
}

