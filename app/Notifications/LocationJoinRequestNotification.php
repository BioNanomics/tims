<?php

namespace App\Notifications;

use App\Models\LocationPendingJoin;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class LocationJoinRequestNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public LocationPendingJoin $pendingJoin)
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
        $location = $this->pendingJoin->location ?? \App\Models\Location::find($this->pendingJoin->location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'join_request', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'join_request', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $roleLabels = [
            'admin' => 'Admin',
            'inventory_manager' => 'Inventory Manager',
            'member' => 'Member',
        ];

        $roleLabel = $roleLabels[$this->pendingJoin->role] ?? $this->pendingJoin->role;

        return (new MailMessage)
            ->subject("New Join Request for {$this->pendingJoin->location->name}")
            ->line("{$this->pendingJoin->user->name} has requested to join {$this->pendingJoin->location->name} as a {$roleLabel}.")
            ->line('This request was submitted via a join link.')
            ->action('Review Request', url('/locations/' . $this->pendingJoin->location_id . '/users'))
            ->line('Please review and approve or reject this request.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $roleLabels = [
            'admin' => 'Admin',
            'inventory_manager' => 'Inventory Manager',
            'member' => 'Member',
        ];

        $roleLabel = $roleLabels[$this->pendingJoin->role] ?? $this->pendingJoin->role;

        return [
            'type' => 'join_request',
            'title' => 'New Join Request',
            'pending_join_id' => $this->pendingJoin->id,
            'user_id' => $this->pendingJoin->user_id,
            'user_name' => $this->pendingJoin->user->name,
            'location_id' => $this->pendingJoin->location_id,
            'location_name' => $this->pendingJoin->location->name,
            'role' => $this->pendingJoin->role,
            'role_label' => $roleLabel,
            'message' => "{$this->pendingJoin->user->name} requested to join as {$roleLabel}",
            'url' => url('/locations/' . $this->pendingJoin->location_id . '/users'),
        ];
    }
}

