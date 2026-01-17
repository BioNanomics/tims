<?php

namespace App\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class WeeklyLowStockSummaryNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;

    /**
     * Create a new notification instance.
     *
     * @param Location $location The location for this summary
     * @param Collection $lowStockItems Collection of items that are low on stock
     */
    public function __construct(
        public Location $location,
        public Collection $lowStockItems
    ) {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock', $this->location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock', $this->location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Weekly Low Stock Summary: ' . $this->location->name)
            ->greeting('Weekly Low Stock Summary')
            ->line('The following items at **' . $this->location->name . '** are currently below their restock thresholds:')
            ->line(''); // Empty line for spacing

        // Build the table
        $tableHeader = '| Item Name | SKU | Current Qty | Threshold | Days Low |';
        $tableSeparator = '|-----------|-----|-------------|-----------|----------|';
        
        $message->line($tableHeader);
        $message->line($tableSeparator);

        foreach ($this->lowStockItems as $item) {
            $daysLow = $this->calculateDaysLow($item);
            $sku = $item->sku ?? 'N/A';
            
            $row = sprintf(
                '| %s | %s | %d | %d | %s |',
                $item->name,
                $sku,
                $item->quantity_on_hand,
                $item->restock_threshold,
                $daysLow
            );
            
            $message->line($row);
        }

        $message->line(''); // Empty line for spacing
        $message->action('View Inventory', url('/locations/' . $this->location->id . '/items'))
            ->line('Please review and restock these items as needed.');

        return $message;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        // Prepare items data for the notification
        $itemsData = $this->lowStockItems->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'restock_threshold' => $item->restock_threshold,
                'days_low' => $this->calculateDaysLow($item),
                'url' => url('/locations/' . $this->location->id . '/items/' . $item->id),
            ];
        })->toArray();

        return [
            'type' => 'low_stock_summary',
            'title' => 'Weekly Low Stock Summary',
            'location_id' => $this->location->id,
            'location_name' => $this->location->name,
            'items_count' => $this->lowStockItems->count(),
            'items' => $itemsData,
            'message' => sprintf(
                '%d items at %s are below restock threshold',
                $this->lowStockItems->count(),
                $this->location->name
            ),
            'url' => url('/locations/' . $this->location->id . '/items'),
        ];
    }

    /**
     * Calculate how many days an item has been below threshold.
     */
    private function calculateDaysLow($item): string
    {
        if ($item->last_low_stock_notification_sent_at) {
            $days = now()->diffInDays($item->last_low_stock_notification_sent_at);
            return $days > 0 ? $days . 'd' : '<1d';
        }
        
        return 'Unknown';
    }
}

