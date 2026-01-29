<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\TrustRelationship;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class TrustRequestNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public TrustRelationship $trustRelationship)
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
        // Explicitly load the requested location to ensure it's available when queued
        $requestedLocation = $this->trustRelationship->requestedLocation
            ?? \App\Models\Location::find($this->trustRelationship->requested_location_id);

        // Also check requester location to ensure it exists
        $requesterLocation = $this->trustRelationship->requesterLocation
            ?? \App\Models\Location::find($this->trustRelationship->requester_location_id);

        // If either location has been deleted, don't send notification
        if (!$requestedLocation || !$requesterLocation) {
            return [];
        }

        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'trust_request', $requestedLocation, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'trust_request', $requestedLocation, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $requesterName = $this->trustRelationship->requesterLocation?->name ?? 'Unknown Location';

        return (new MailMessage)
            ->subject("New Trust Request from {$requesterName}")
            ->line("{$requesterName} has requested to establish a trust relationship.")
            ->action('Review Request', url('/locations/' . $this->trustRelationship->requested_location_id . '/trust-relationships'))
            ->line('Please review and approve or reject this request.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $requesterName = $this->trustRelationship->requesterLocation?->name ?? 'Unknown Location';

        return [
            'type' => 'trust_request',
            'title' => 'New Trust Request',
            'trust_relationship_id' => $this->trustRelationship->id,
            'requester_location_id' => $this->trustRelationship->requester_location_id,
            'requester_location_name' => $requesterName,
            'requested_location_id' => $this->trustRelationship->requested_location_id,
            'message' => "New trust request from {$requesterName}",
            'url' => url('/locations/' . $this->trustRelationship->requested_location_id . '/trust-relationships'),
        ];
    }
}
