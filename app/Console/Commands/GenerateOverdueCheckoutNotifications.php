<?php

namespace App\Console\Commands;

use App\Models\ItemCheckout;
use App\Notifications\CheckoutOverdueNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class GenerateOverdueCheckoutNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:generate-overdue-checkouts';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate notifications for overdue item checkouts';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Checking for overdue checkouts...');

        $notificationCount = 0;
        $checkoutCount = 0;

        // Process overdue checkouts in chunks to avoid loading all data into memory
        // This prevents memory leaks when dealing with large datasets
        ItemCheckout::overdue()
            ->whereNull('overdue_notification_sent_at')
            ->with(['item.location', 'user'])
            ->chunk(100, function ($checkouts) use (&$notificationCount, &$checkoutCount) {
                foreach ($checkouts as $checkout) {
                    try {
                        $recipients = collect();

                        // Add the user who checked out the item
                        $recipients->push($checkout->user);

                        // Add all inventory managers and admins of the location
                        $locationManagers = $checkout->item->location->users()
                            ->wherePivotIn('role', ['admin', 'inventory_manager'])
                            ->get();

                        $recipients = $recipients->merge($locationManagers)->unique('id');

                        if ($recipients->isEmpty()) {
                            $this->warn("No recipients found for checkout ID: {$checkout->id}");
                            continue;
                        }

                        // Send notification to all recipients
                        Notification::send($recipients, new CheckoutOverdueNotification($checkout));

                        // Mark the checkout as notified
                        $checkout->update(['overdue_notification_sent_at' => now()]);

                        $notificationCount += $recipients->count();
                        $checkoutCount++;

                        $daysOverdue = (int) abs(now()->diffInDays($checkout->expected_return_at));
                        $this->line("Sent notification for: {$checkout->item->name} ({$daysOverdue} days overdue) to {$recipients->count()} users");

                        // Explicitly unset to help garbage collection
                        unset($recipients, $locationManagers);
                    } catch (\Throwable $e) {
                        // Log the error but continue processing other checkouts
                        \Log::channel('notifications')->error('Failed to send overdue checkout notification', [
                            'checkout_id' => $checkout->id,
                            'item_id' => $checkout->item_id,
                            'user_id' => $checkout->user_id,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);

                        $this->error("Failed to send notification for checkout ID: {$checkout->id} - {$e->getMessage()}");
                    }
                }
            });

        if ($checkoutCount === 0) {
            $this->info('No new overdue checkouts found.');
            return Command::SUCCESS;
        }

        $this->info("Successfully sent {$notificationCount} notifications for {$checkoutCount} overdue checkouts.");

        return Command::SUCCESS;
    }
}

