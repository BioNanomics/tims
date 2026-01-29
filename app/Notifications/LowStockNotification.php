<?php

namespace App\Notifications;

use App\Models\Item;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class LowStockNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Item $item)
    {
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

        // Explicitly load the location to ensure it's available when queued
        $location = $this->item->location ?? \App\Models\Location::find($this->item->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_immediate', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_immediate', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Low Stock Alert: ' . $this->item->name)
            ->line('The item "' . $this->item->name . '" is running low on stock.')
            ->line('Current quantity: ' . $this->item->quantity_on_hand)
            ->line('Restock threshold: ' . $this->item->restock_threshold)
            ->action('View Item', url('/locations/' . $this->item->location_id . '/items/' . $this->item->id))
            ->line('Please restock this item soon.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'low_stock_immediate',
            'title' => 'Low Stock Alert',
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'location_id' => $this->item->location_id,
            'location_name' => $this->item->location->name,
            'quantity_on_hand' => $this->item->quantity_on_hand,
            'restock_threshold' => $this->item->restock_threshold,
            'message' => "Low stock alert for {$this->item->name} (Qty: {$this->item->quantity_on_hand})",
            'url' => url('/locations/' . $this->item->location_id . '/items/' . $this->item->id),
        ];
    }
}
