<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\TrustRelationship;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TrustRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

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
        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'trust_request', $this->trustRelationship->trustedLocation, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'trust_request', $this->trustRelationship->trustedLocation, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("New Trust Request from {$this->trustRelationship->trustingLocation->name}")
            ->line("{$this->trustRelationship->trustingLocation->name} has requested to establish a trust relationship.")
            ->action('Review Request', url('/locations/' . $this->trustRelationship->trusted_location_id . '/trust-relationships'))
            ->line('Please review and approve or reject this request.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'trust_request',
            'trust_relationship_id' => $this->trustRelationship->id,
            'trusting_location_id' => $this->trustRelationship->trusting_location_id,
            'trusting_location_name' => $this->trustRelationship->trustingLocation->name,
            'trusted_location_id' => $this->trustRelationship->trusted_location_id,
            'message' => "New trust request from {$this->trustRelationship->trustingLocation->name}",
        ];
    }
}
