<?php

namespace App\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\Transfer;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the original sender that a return waiting for them was withdrawn, so there's nothing
 * left to accept or reject. Goes to whoever gets transfer requests, like the return itself.
 */
class TransferReturnWithdrawnNotification extends Notification implements ShouldQueue
{
    use HandlesNotificationFailures, Queueable, SerializesModels;

    public function __construct(public Transfer $transfer)
    {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $location = $this->transfer->destinationLocation ?? Location::find($this->transfer->destination_location_id);

        return array_keys(array_filter([
            'database' => NotificationPreference::shouldNotify($notifiable, 'transfer_request', $location, 'in_app'),
            'mail' => NotificationPreference::shouldNotify($notifiable, 'transfer_request', $location, 'email'),
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Return Withdrawn by {$this->transfer->sourceLocation->name}")
            ->line($this->message())
            ->line('They are keeping the items. No stock or charge has moved, and you don\'t need to do anything.')
            ->action('View Transfer', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'transfer_request',
            'title' => 'Return Withdrawn',
            'transfer_id' => $this->transfer->id,
            'source_location_id' => $this->transfer->source_location_id,
            'source_location_name' => $this->transfer->sourceLocation->name,
            'message' => $this->message(),
            'url' => $this->url(),
        ];
    }

    private function message(): string
    {
        return "{$this->transfer->sourceLocation->name} withdrew the return of transfer #{$this->transfer->return_of_transfer_id}.";
    }

    private function url(): string
    {
        return url("/locations/{$this->transfer->destination_location_id}/transfers/{$this->transfer->id}");
    }
}
