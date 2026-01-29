<?php

namespace App\Notifications;

use App\Models\AccessRequest;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class AccessRequestNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public AccessRequest $accessRequest)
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

        // Explicitly load the location to ensure it's available when queued
        $location = $this->accessRequest->location ?? \App\Models\Location::find($this->accessRequest->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'access_request', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'access_request', $location, 'email')) {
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
            ->subject("New Access Request for {$this->accessRequest->location->name}")
            ->line("{$this->accessRequest->user->name} has requested access to {$this->accessRequest->location->name}.")
            ->line("Message: {$this->accessRequest->message}")
            ->action('Review Request', url('/locations/' . $this->accessRequest->location_id . '/access-requests'))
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
            'type' => 'access_request',
            'title' => 'New Access Request',
            'access_request_id' => $this->accessRequest->id,
            'user_id' => $this->accessRequest->user_id,
            'user_name' => $this->accessRequest->user->name,
            'location_id' => $this->accessRequest->location_id,
            'location_name' => $this->accessRequest->location->name,
            'message' => "New access request from {$this->accessRequest->user->name}",
            'url' => url('/locations/' . $this->accessRequest->location_id . '/access-requests'),
        ];
    }
}
