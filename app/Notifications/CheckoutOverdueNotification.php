<?php

namespace App\Notifications;

use App\Models\ItemCheckout;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class CheckoutOverdueNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public ItemCheckout $checkout)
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

        // Handle nested relationship: checkout->item->location
        // Explicitly load to ensure it's available when queued
        $item = $this->checkout->item ?? \App\Models\Item::find($this->checkout->item_id);
        $location = $item?->location ?? \App\Models\Location::find($item?->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'checkout_overdue', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'checkout_overdue', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $daysOverdue = (int) abs(now()->diffInDays($this->checkout->expected_return_at));

        return (new MailMessage)
            ->subject("Overdue Checkout: {$this->checkout->item->name}")
            ->line("You have an overdue item checkout.")
            ->line("Item: {$this->checkout->item->name}")
            ->line("Quantity: {$this->checkout->quantity}")
            ->line("Expected Return: {$this->checkout->expected_return_at->format('M d, Y')}")
            ->line("Days Overdue: {$daysOverdue}")
            ->action('Return Item', url('/locations/' . $this->checkout->item->location_id . '/items/' . $this->checkout->item_id))
            ->line('Please return this item as soon as possible.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'checkout_overdue',
            'title' => 'Overdue Checkout',
            'checkout_id' => $this->checkout->id,
            'item_id' => $this->checkout->item_id,
            'item_name' => $this->checkout->item->name,
            'location_id' => $this->checkout->item->location_id,
            'quantity' => $this->checkout->quantity,
            'expected_return_at' => $this->checkout->expected_return_at->toDateTimeString(),
            'days_overdue' => (int) abs(now()->diffInDays($this->checkout->expected_return_at)),
            'message' => "Overdue checkout for {$this->checkout->item->name}",
            'url' => url('/locations/' . $this->checkout->item->location_id . '/items/' . $this->checkout->item_id),
        ];
    }
}
