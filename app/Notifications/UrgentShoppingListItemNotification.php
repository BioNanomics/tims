<?php

namespace App\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\ShoppingListItem;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class UrgentShoppingListItemNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     *
     * @param ShoppingListItem $shoppingListItem The shopping list item that needs urgent attention
     */
    public function __construct(
        public ShoppingListItem $shoppingListItem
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
        // Explicitly load the location to ensure it's available when queued
        $location = $this->shoppingListItem->location ?? \App\Models\Location::find($this->shoppingListItem->location_id);
        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_urgent', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_urgent', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $item = $this->shoppingListItem;
        $location = $item->location;
        $daysUntil = $this->getDaysUntilNeeded();

        $subject = 'Urgent: Shopping List Item Needed Soon';
        if ($daysUntil < 0) {
            $subject = 'Urgent: Overdue Shopping List Item';
        }

        $message = (new MailMessage)
            ->subject($subject . ' - ' . $location->name)
            ->greeting('Urgent Shopping List Item')
            ->line('An urgent shopping list item at **' . $location->name . '** requires your attention:')
            ->line('')
            ->line('**Item:** ' . $item->item_name)
            ->line('**Quantity:** ' . $item->quantity)
            ->line('**Needed By:** ' . ($item->needed_by ? $item->needed_by->format('M d, Y') : 'N/A'))
            ->line('**Status:** ' . $this->getItemStatus());

        if ($item->vendor) {
            $message->line('**Vendor:** ' . $item->vendor->name);
        }

        if ($item->product_url) {
            $message->line('**Product URL:** ' . $item->product_url);
        }

        if ($item->notes) {
            $message->line('**Notes:** ' . $item->notes);
        }

        $message->line('')
            ->action('View Shopping List', url('/locations/' . $location->id . '/shopping-list'))
            ->line('Please order this item as soon as possible.');

        return $message;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $item = $this->shoppingListItem;
        $location = $item->location;

        return [
            'type' => 'shopping_list_urgent',
            'title' => 'Urgent Shopping List Item',
            'shopping_list_item_id' => $item->id,
            'item_name' => $item->item_name,
            'quantity' => $item->quantity,
            'needed_by' => $item->needed_by?->format('Y-m-d'),
            'status' => $this->getItemStatus(),
            'vendor_name' => $item->vendor?->name,
            'product_url' => $item->product_url,
            'notes' => $item->notes,
            'location_id' => $location->id,
            'location_name' => $location->name,
            'message' => sprintf(
                '%s needs to be ordered at %s (%s)',
                $item->item_name,
                $location->name,
                $this->getItemStatus()
            ),
            'url' => url('/locations/' . $location->id . '/shopping-list'),
        ];
    }

    /**
     * Get the number of days until the item is needed (negative if overdue).
     */
    private function getDaysUntilNeeded(): int
    {
        if (!$this->shoppingListItem->needed_by) {
            return 999; // Large number to indicate no deadline
        }

        return now()->diffInDays($this->shoppingListItem->needed_by, false);
    }

    /**
     * Get the status of the shopping list item.
     */
    private function getItemStatus(): string
    {
        if (!$this->shoppingListItem->needed_by) {
            return 'No deadline';
        }

        $daysUntil = $this->getDaysUntilNeeded();

        if ($daysUntil < 0) {
            $daysOverdue = abs($daysUntil);
            return $daysOverdue . ' day' . ($daysOverdue > 1 ? 's' : '') . ' overdue';
        }

        if ($daysUntil == 0) {
            return 'Due today';
        }

        return 'Due in ' . $daysUntil . ' day' . ($daysUntil > 1 ? 's' : '');
    }
}

