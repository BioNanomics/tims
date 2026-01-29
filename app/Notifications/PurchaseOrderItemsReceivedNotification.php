<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PurchaseOrderItemsReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;

    /**
     * Create a new notification instance.
     *
     * @param PurchaseOrder $purchaseOrder The purchase order that received items
     * @param array $receivedItems Array of items that were received (each item has 'name' and 'quantity_received')
     * @param bool $isFullyReceived Whether the purchase order is now fully received
     */
    public function __construct(
        public PurchaseOrder $purchaseOrder,
        public array $receivedItems,
        public bool $isFullyReceived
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

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_received', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'purchase_order_items_received', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $itemCount = count($this->receivedItems);
        $subject = 'Items Received for Purchase Order ' . $this->purchaseOrder->order_number;

        $message = (new MailMessage)
            ->subject($subject)
            ->greeting('Items Received')
            ->line('Items have been received for a purchase order you are subscribed to:');

        // Add each received item
        foreach ($this->receivedItems as $item) {
            $message->line('• ' . $item['name'] . ' (Qty: ' . $item['quantity_received'] . ')');
        }

        $message->line('')
            ->line('**Purchase Order:** ' . $this->purchaseOrder->order_number)
            ->line('**Vendor:** ' . $this->purchaseOrder->vendor->name)
            ->line('**Status:** ' . ($this->isFullyReceived ? 'Fully Received' : 'Partially Received'));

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
        $itemCount = count($this->receivedItems);
        $itemNames = collect($this->receivedItems)->pluck('name')->take(3)->implode(', ');
        
        if ($itemCount > 3) {
            $itemNames .= ' and ' . ($itemCount - 3) . ' more';
        }

        $message = $itemCount === 1
            ? "Item received: {$itemNames}"
            : "Items received: {$itemNames}";

        return [
            'type' => 'purchase_order_items_received',
            'title' => 'Items Received',
            'message' => $message,
            'purchase_order_id' => $this->purchaseOrder->id,
            'purchase_order_number' => $this->purchaseOrder->order_number,
            'vendor_name' => $this->purchaseOrder->vendor->name,
            'location_id' => $this->purchaseOrder->location_id,
            'location_name' => $this->purchaseOrder->location->name,
            'received_items' => $this->receivedItems,
            'item_count' => $itemCount,
            'is_fully_received' => $this->isFullyReceived,
            'status' => $this->isFullyReceived ? 'Fully Received' : 'Partially Received',
            'url' => url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id),
        ];
    }
}

