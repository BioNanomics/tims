<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class GenerateLowStockNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:generate-low-stock';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate low stock notifications for items that are below their restock threshold';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Checking for low stock items...');

        // Find all items where quantity_on_hand is less than or equal to restock_threshold
        $lowStockItems = Item::whereColumn('quantity_on_hand', '<=', 'restock_threshold')
            ->with(['location.users'])
            ->get();

        if ($lowStockItems->isEmpty()) {
            $this->info('No low stock items found.');
            return 0;
        }

        $this->info("Found {$lowStockItems->count()} low stock items.");

        $notificationCount = 0;

        foreach ($lowStockItems as $item) {
            try {
                // Get all managers and admins for the location
                $recipients = $item->location->users()
                    ->wherePivotIn('role', ['admin', 'inventory_manager'])
                    ->get();

                if ($recipients->isEmpty()) {
                    $this->warn("No managers/admins found for location: {$item->location->name}");
                    continue;
                }

                // Send notification to all managers and admins
                Notification::send($recipients, new LowStockNotification($item));

                $notificationCount += $recipients->count();

                $this->line("Sent notification for: {$item->name} (Qty: {$item->quantity_on_hand}/{$item->restock_threshold}) to {$recipients->count()} users");
            } catch (\Throwable $e) {
                // Log the error but continue processing other items
                \Log::channel('notifications')->error('Failed to send low stock notification', [
                    'item_id' => $item->id,
                    'item_name' => $item->name,
                    'location_id' => $item->location_id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                $this->error("Failed to send notification for item: {$item->name} - {$e->getMessage()}");
            }
        }

        $this->info("Successfully sent {$notificationCount} notifications for {$lowStockItems->count()} low stock items.");

        return 0;
    }
}

