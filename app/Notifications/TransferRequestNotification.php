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

class TransferRequestNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     *
     * @param Transfer $transfer The transfer that needs approval
     * @param string $approvalType Either 'sender' or 'receiver' to indicate who needs to approve
     */
    public function __construct(
        public Transfer $transfer,
        public string $approvalType = 'receiver'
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

        // Determine which location to use for preference checking
        // Explicitly load the location to ensure it's available when queued
        if ($this->approvalType === 'sender') {
            $location = $this->transfer->sourceLocation ?? \App\Models\Location::find($this->transfer->source_location_id);
        } else {
            $location = $this->transfer->destinationLocation ?? \App\Models\Location::find($this->transfer->destination_location_id);
        }

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_request', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'transfer_request', $location, 'email')) {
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

        if ($this->approvalType === 'sender') {
            // Notification to sender (source location) requesting their approval
            $otherLocationName = $this->transfer->destinationLocation?->name ?? 'Unknown Location';
            $locationId = $this->transfer->source_location_id;

            $message = (new MailMessage)
                ->subject("{$transferType} Approval Required - Request from {$otherLocationName}")
                ->line("Your approval is required for a {$transferType} request.")
                ->line("To: {$otherLocationName}");

            // Add item information
            $this->addItemInformation($message);

            return $message
                ->line("Type: {$transferType}")
                ->action('Review & Approve', url('/locations/' . $locationId . '/transfers/' . $this->transfer->id))
                ->line('Please review and approve or reject this request.');
        } else {
            // Notification to receiver (destination location) requesting their approval
            $otherLocationName = $this->transfer->sourceLocation?->name ?? 'Unknown Location';
            $locationId = $this->transfer->destination_location_id;

            $message = (new MailMessage)
                ->subject("New {$transferType} Request from {$otherLocationName}")
                ->line("You have received a new {$transferType} request.")
                ->line("From: {$otherLocationName}");

            // Add item information
            $this->addItemInformation($message);

            return $message
                ->line("Type: {$transferType}")
                ->action('Review & Approve', url('/locations/' . $locationId . '/transfers/' . $this->transfer->id))
                ->line('Please review and approve or reject this request.');
        }
    }

    /**
     * Add item information to the mail message.
     */
    protected function addItemInformation(MailMessage $message): void
    {
        $transferItems = $this->transfer->transferItems;

        // Handle empty transfer items gracefully
        if ($transferItems->isEmpty()) {
            $message->line("Items: No items specified");
            return;
        }

        // Single item transfer
        if ($transferItems->count() === 1) {
            $item = $transferItems->first();
            $itemName = $item->sourceItem?->name ?? $item->source_item_name ?? 'Unknown Item';
            $quantity = $item->quantity;
            $message->line("Item: {$itemName} (Qty: {$quantity})");
        } else {
            // Multi-item transfer
            $message->line("Items:");
            foreach ($transferItems as $item) {
                $itemName = $item->sourceItem?->name ?? $item->source_item_name ?? 'Unknown Item';
                $quantity = $item->quantity;
                $message->line("  • {$itemName} (Qty: {$quantity})");
            }
        }
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $transferType = $this->transfer->transfer_type === 'loan' ? 'Loan' : 'Transfer';

        if ($this->approvalType === 'sender') {
            // Notification to sender (source location)
            $otherLocationName = $this->transfer->destinationLocation?->name ?? 'Unknown Location';
            $locationId = $this->transfer->source_location_id;

            return [
                'type' => 'transfer_request',
                'approval_type' => 'sender',
                'title' => "{$transferType} Approval Required",
                'transfer_id' => $this->transfer->id,
                'transfer_type' => $this->transfer->transfer_type,
                'source_location_id' => $this->transfer->source_location_id,
                'destination_location_id' => $this->transfer->destination_location_id,
                'destination_location_name' => $otherLocationName,
                'quantity_requested' => $this->transfer->quantity_requested,
                'message' => "Approval required for {$transferType} to {$otherLocationName}",
                'url' => url('/locations/' . $locationId . '/transfers/' . $this->transfer->id),
            ];
        } else {
            // Notification to receiver (destination location)
            $otherLocationName = $this->transfer->sourceLocation?->name ?? 'Unknown Location';
            $locationId = $this->transfer->destination_location_id;

            return [
                'type' => 'transfer_request',
                'approval_type' => 'receiver',
                'title' => "New {$transferType} Request",
                'transfer_id' => $this->transfer->id,
                'transfer_type' => $this->transfer->transfer_type,
                'source_location_id' => $this->transfer->source_location_id,
                'source_location_name' => $otherLocationName,
                'destination_location_id' => $this->transfer->destination_location_id,
                'quantity_requested' => $this->transfer->quantity_requested,
                'message' => "New {$transferType} request from {$otherLocationName}",
                'url' => url('/locations/' . $locationId . '/transfers/' . $this->transfer->id),
            ];
        }
    }
}
