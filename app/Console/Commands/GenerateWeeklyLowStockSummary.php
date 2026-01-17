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

        // Find all items where quantity_on_hand is less than or equal to restock_threshold
        $lowStockItems = Item::whereColumn('quantity_on_hand', '<=', 'restock_threshold')
            ->whereNotNull('restock_threshold')
            ->with(['location.users'])
            ->get();

        if ($lowStockItems->isEmpty()) {
            $this->info('No low stock items found.');
            return 0;
        }

        $this->info("Found {$lowStockItems->count()} low stock items.");

        // Group items by location
        $itemsByLocation = $lowStockItems->groupBy('location_id');

        $totalNotifications = 0;
        $locationsProcessed = 0;

        foreach ($itemsByLocation as $locationId => $items) {
            try {
                $location = $items->first()->location;

                // Get all managers and admins for the location
                $recipients = $location->users()
                    ->wherePivotIn('role', ['admin', 'inventory_manager'])
                    ->get();

                if ($recipients->isEmpty()) {
                    $this->warn("No managers/admins found for location: {$location->name}");
                    continue;
                }

                // Send summary notification to all managers and admins
                Notification::send($recipients, new WeeklyLowStockSummaryNotification($location, $items));

                $totalNotifications += $recipients->count();
                $locationsProcessed++;

                $this->line(sprintf(
                    "Sent summary for %s: %d items to %d users",
                    $location->name,
                    $items->count(),
                    $recipients->count()
                ));

                // Log the notification
                \Log::channel('notifications')->info('Weekly low stock summary sent', [
                    'location_id' => $location->id,
                    'location_name' => $location->name,
                    'items_count' => $items->count(),
                    'recipients_count' => $recipients->count(),
                    'items' => $items->map(fn($item) => [
                        'id' => $item->id,
                        'name' => $item->name,
                        'sku' => $item->sku,
                        'quantity_on_hand' => $item->quantity_on_hand,
                        'restock_threshold' => $item->restock_threshold,
                    ])->toArray(),
                ]);
            } catch (\Throwable $e) {
                // Log the error but continue processing other locations
                \Log::channel('notifications')->error('Failed to send weekly low stock summary', [
                    'location_id' => $locationId,
                    'location_name' => $items->first()->location->name ?? 'Unknown',
                    'items_count' => $items->count(),
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                $this->error("Failed to send summary for location ID {$locationId}: {$e->getMessage()}");
            }
        }

        $this->info(sprintf(
            "Successfully sent %d notifications for %d locations with low stock items.",
            $totalNotifications,
            $locationsProcessed
        ));

        return 0;
    }
}

