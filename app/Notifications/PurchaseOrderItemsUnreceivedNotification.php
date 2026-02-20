<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PurchaseOrderItemsUnreceivedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;

    /**
     * Create a new notification instance.
     *
     * @param PurchaseOrder $purchaseOrder The purchase order that had items unreceived
     * @param array $unreceivedItems Array of items that were unreceived (each item has 'name' and 'quantity_unreceived')
     */
    public function __construct(
        public PurchaseOrder $purchaseOrder,
        public array $unreceivedItems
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

        // Explicitly load the location to ensure it's available when queued
        $location = $this->purchaseOrder->location ?? \App\Models\Location::find($this->purchaseOrder->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_unreceived', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_unreceived', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $itemCount = count($this->unreceivedItems);
        $subject = 'Items Un-received for Purchase Order ' . $this->purchaseOrder->order_number;

        $message = (new MailMessage)
            ->subject($subject)
            ->greeting('Items Un-received')
            ->line('Items have been un-received from a purchase order you are subscribed to:');

        // Add each unreceived item
        foreach ($this->unreceivedItems as $item) {
            $message->line('• ' . $item['name'] . ' (Qty: ' . $item['quantity_unreceived'] . ')');
        }

        $message->line('')
            ->line('**Purchase Order:** ' . $this->purchaseOrder->order_number)
            ->line('**Vendor:** ' . $this->purchaseOrder->vendor->name)
            ->line('**Status:** ' . ucfirst(str_replace('_', ' ', $this->purchaseOrder->status)));

        $message->action('View Purchase Order', url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id));

        return $message;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $itemCount = count($this->unreceivedItems);
        $itemNames = collect($this->unreceivedItems)->pluck('name')->take(3)->implode(', ');
        
        if ($itemCount > 3) {
            $itemNames .= ' and ' . ($itemCount - 3) . ' more';
        }

        $message = $itemCount === 1
            ? "Item un-received: {$itemNames}"
            : "Items un-received: {$itemNames}";

        return [
            'type' => 'purchase_order_items_unreceived',
            'title' => 'Items Un-received',
            'message' => $message,
            'purchase_order_id' => $this->purchaseOrder->id,
            'purchase_order_number' => $this->purchaseOrder->order_number,
            'vendor_name' => $this->purchaseOrder->vendor->name,
            'location_id' => $this->purchaseOrder->location_id,
            'location_name' => $this->purchaseOrder->location->name,
            'unreceived_items' => $this->unreceivedItems,
            'item_count' => $itemCount,
            'status' => ucfirst(str_replace('_', ' ', $this->purchaseOrder->status)),
            'url' => url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id),
        ];
    }
}

