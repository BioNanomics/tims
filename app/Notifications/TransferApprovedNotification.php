<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class TransferApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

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

        // Explicitly load the source location to ensure it's available
        // This is critical because the notification is queued and the relationship
        // may not be loaded when the queue worker processes it
        $location = $this->transfer->sourceLocation ?? \App\Models\Location::find($this->transfer->source_location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_approved', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_approved', $location, 'email')) {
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
        $quantityApproved = $this->transfer->quantity_approved ?? $this->transfer->quantity_requested;

        return (new MailMessage)
            ->subject("{$transferType} Approved by {$this->transfer->destinationLocation->name}")
            ->line("Your {$transferType} request has been approved!")
            ->line("To: {$this->transfer->destinationLocation->name}")
            ->line("Quantity Approved: {$quantityApproved}")
            ->action('View Transfer', url('/locations/' . $this->transfer->source_location_id . '/transfers/' . $this->transfer->id))
            ->line('You can now complete the transfer.');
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
            'type' => 'transfer_approved',
            'title' => "{$transferType} Approved",
            'transfer_id' => $this->transfer->id,
            'transfer_type' => $this->transfer->transfer_type,
            'destination_location_id' => $this->transfer->destination_location_id,
            'destination_location_name' => $this->transfer->destinationLocation->name,
            'quantity_approved' => $this->transfer->quantity_approved ?? $this->transfer->quantity_requested,
            'message' => "Transfer approved by {$this->transfer->destinationLocation->name}",
            'url' => url('/locations/' . $this->transfer->source_location_id . '/transfers/' . $this->transfer->id),
        ];
    }
}
