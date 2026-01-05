<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\Transfer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TransferRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Transfer $transfer)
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

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_request', $this->transfer->destinationLocation, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_request', $this->transfer->destinationLocation, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $transferType = $this->transfer->transfer_type === 'loan' ? 'Loan' : 'Transfer';

        return (new MailMessage)
            ->subject("New {$transferType} Request from {$this->transfer->sourceLocation->name}")
            ->line("You have received a new {$transferType} request.")
            ->line("From: {$this->transfer->sourceLocation->name}")
            ->line("Quantity: {$this->transfer->quantity_requested}")
            ->line("Type: {$transferType}")
            ->action('View Transfer', url('/locations/' . $this->transfer->destination_location_id . '/transfers/' . $this->transfer->id))
            ->line('Please review and approve or reject this request.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $transferType = $this->transfer->transfer_type === 'loan' ? 'Loan' : 'Transfer';

        return [
            'type' => 'transfer_request',
            'title' => "New {$transferType} Request",
            'transfer_id' => $this->transfer->id,
            'transfer_type' => $this->transfer->transfer_type,
            'source_location_id' => $this->transfer->source_location_id,
            'source_location_name' => $this->transfer->sourceLocation->name,
            'destination_location_id' => $this->transfer->destination_location_id,
            'quantity_requested' => $this->transfer->quantity_requested,
            'message' => "New {$this->transfer->transfer_type} request from {$this->transfer->sourceLocation->name}",
            'url' => url('/locations/' . $this->transfer->destination_location_id . '/transfers/' . $this->transfer->id),
        ];
    }
}
