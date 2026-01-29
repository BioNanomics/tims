<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\PurchaseOrder;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

class ShoppingListItemOrderedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures;

    /**
     * Create a new notification instance.
     *
     * @param PurchaseOrder $purchaseOrder The purchase order that was created
     * @param array $items Array of items for this user (each item has 'name' and 'quantity')
     */
    public function __construct(
        public PurchaseOrder $purchaseOrder,
        public array $items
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

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_item_ordered', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_item_ordered', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $itemCount = count($this->items);
        $subject = $itemCount === 1 
            ? 'Shopping List Item Ordered' 
            : 'Shopping List Items Ordered';

        $message = (new MailMessage)
            ->subject($subject)
            ->greeting('Shopping List Item' . ($itemCount > 1 ? 's' : '') . ' Ordered')
            ->line('Your shopping list item' . ($itemCount > 1 ? 's have' : ' has') . ' been added to a purchase order:');

        // Add each item
        foreach ($this->items as $item) {
            $message->line('• ' . $item['name'] . ' (Qty: ' . $item['quantity'] . ')');
        }

        $message->line('')
            ->line('**Purchase Order:** ' . $this->purchaseOrder->order_number)
            ->line('**Vendor:** ' . $this->purchaseOrder->vendor->name);

        if ($this->purchaseOrder->expected_delivery_date) {
            $message->line('**Expected Delivery:** ' . $this->purchaseOrder->expected_delivery_date->format('M d, Y'));
        }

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
        $itemCount = count($this->items);
        $itemNames = collect($this->items)->pluck('name')->take(3)->implode(', ');
        
        if ($itemCount > 3) {
            $itemNames .= ' and ' . ($itemCount - 3) . ' more';
        }

        $message = $itemCount === 1
            ? "Your shopping list item ({$itemNames}) has been ordered"
            : "Your shopping list items ({$itemNames}) have been ordered";

        return [
            'type' => 'shopping_list_item_ordered',
            'title' => 'Shopping List Item' . ($itemCount > 1 ? 's' : '') . ' Ordered',
            'message' => $message,
            'purchase_order_id' => $this->purchaseOrder->id,
            'purchase_order_number' => $this->purchaseOrder->order_number,
            'vendor_name' => $this->purchaseOrder->vendor->name,
            'location_id' => $this->purchaseOrder->location_id,
            'location_name' => $this->purchaseOrder->location->name,
            'items' => $this->items,
            'item_count' => $itemCount,
            'expected_delivery_date' => $this->purchaseOrder->expected_delivery_date?->toDateString(),
            'url' => url('/locations/' . $this->purchaseOrder->location_id . '/purchase-orders/' . $this->purchaseOrder->id),
        ];
    }
}

