<?php

namespace App\Notifications;

use App\Models\Item;
use App\Models\NotificationPreference;
use App\Models\StorageLocation;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class LowStockNotification extends Notification implements ShouldQueue
{
    use HandlesNotificationFailures, Queueable, SerializesModels;

    /**
     * The quantity and threshold this alert is about, captured when the alert is created:
     * spare quantity vs. the item's threshold for an item-wide alert, or the shelf quantity
     * at $storageLocation (minus check-outs from it) vs. that location's threshold. (Pivot data doesn't survive queue
     * serialization, so these are stored as plain values.)
     */
    public int $alertQuantity;

    public ?int $alertThreshold;

    /**
     * Create a new notification instance.
     *
     * @param  StorageLocation|null  $storageLocation  Set for a per-location threshold alert (with pivot loaded)
     */
    public function __construct(public Item $item, public ?StorageLocation $storageLocation = null)
    {
        if ($storageLocation !== null && $storageLocation->pivot !== null) {
            $this->alertQuantity = $item->lowStockQuantityAt($storageLocation);
            $this->alertThreshold = $storageLocation->pivot->restock_threshold !== null ? (int) $storageLocation->pivot->restock_threshold : null;
        } else {
            $this->alertQuantity = $item->spare_quantity;
            $this->alertThreshold = $item->restock_threshold;
        }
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
        $message = (new MailMessage)
            ->subject('Low Stock Alert: '.$this->item->name)
            ->line('The item "'.$this->item->name.'" is running low on stock.');

        if ($this->storageLocation) {
            $message->line('Location: '.$this->storageLocation->path)
                ->line('Quantity at this location: '.$this->alertQuantity);
        } else {
            $message->line('Quantity in storage: '.$this->alertQuantity);
        }

        return $message
            ->line('Restock threshold: '.$this->alertThreshold)
            ->action('View Item', url('/locations/'.$this->item->location_id.'/items/'.$this->item->id))
            ->line('Please restock this item soon.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $message = $this->storageLocation
            ? "Low stock alert for {$this->item->name} at {$this->storageLocation->path} (Qty: {$this->alertQuantity})"
            : "Low stock alert for {$this->item->name} (Qty: {$this->alertQuantity})";

        return [
            'type' => 'low_stock_immediate',
            'title' => 'Low Stock Alert',
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'location_id' => $this->item->location_id,
            'location_name' => $this->item->location->name,
            'quantity_on_hand' => $this->item->quantity_on_hand,
            'restock_threshold' => $this->item->restock_threshold,
            'alert_quantity' => $this->alertQuantity,
            'alert_threshold' => $this->alertThreshold,
            'storage_location_id' => $this->storageLocation?->id,
            'storage_location_path' => $this->storageLocation?->path,
            'message' => $message,
            'url' => url('/locations/'.$this->item->location_id.'/items/'.$this->item->id),
        ];
    }
}
