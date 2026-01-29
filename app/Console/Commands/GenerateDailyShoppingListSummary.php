<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\ShoppingListItem;
use App\Notifications\DailyShoppingListSummaryNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class GenerateDailyShoppingListSummary extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:generate-daily-shopping-list-summary';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate daily shopping list summary notifications for items needed within 7 days or overdue';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Generating daily shopping list summaries...');

        $totalNotifications = 0;
        $locationsProcessed = 0;
        $totalItems = 0;

        // Process locations in chunks to avoid loading all data into memory at once
        // This prevents memory leaks when dealing with large datasets
        Location::chunk(50, function ($locations) use (&$totalNotifications, &$locationsProcessed, &$totalItems) {
            foreach ($locations as $location) {
                try {
                    // Find shopping list items for this location that are:
                    // - Needed within the next 7 days (inclusive), OR
                    // - Overdue (needed_by date is in the past)
                    $upcomingItems = $location->shoppingListItems()
                        ->where(function ($query) {
                            $query->where('needed_by', '<=', now()->addDays(7))
                                ->orWhere('needed_by', '<', now());
                        })
                        ->whereNotNull('needed_by')
                        ->orderBy('needed_by', 'asc')
                        ->get();

                    if ($upcomingItems->isEmpty()) {
                        continue;
                    }

                    $totalItems += $upcomingItems->count();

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
                    Notification::send($recipients, new DailyShoppingListSummaryNotification(
                        $location->id,
                        $upcomingItems->pluck('id')->toArray()
                    ));

                    $totalNotifications += $recipients->count();
                    $locationsProcessed++;

                    $this->line(sprintf(
                        "Sent summary for %s: %d items to %d users",
                        $location->name,
                        $upcomingItems->count(),
                        $recipients->count()
                    ));

                    // Log the notification
                    \Log::channel('notifications')->info('Daily shopping list summary sent', [
                        'location_id' => $location->id,
                        'location_name' => $location->name,
                        'items_count' => $upcomingItems->count(),
                        'recipients_count' => $recipients->count(),
                        'items' => $upcomingItems->map(fn($item) => [
                            'id' => $item->id,
                            'item_name' => $item->item_name,
                            'quantity' => $item->quantity,
                            'needed_by' => $item->needed_by?->format('Y-m-d'),
                            'vendor_id' => $item->vendor_id,
                        ])->toArray(),
                    ]);

                    // Explicitly unset to help garbage collection
                    unset($upcomingItems, $recipients);
                } catch (\Throwable $e) {
                    // Log the error but continue processing other locations
                    \Log::channel('notifications')->error('Failed to send daily shopping list summary', [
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
            $this->info('No upcoming or overdue shopping list items found.');
            return 0;
        }

        $this->info(sprintf(
            "Successfully sent %d notifications for %d locations with %d shopping list items.",
            $totalNotifications,
            $locationsProcessed,
            $totalItems
        ));

        return 0;
    }
}

