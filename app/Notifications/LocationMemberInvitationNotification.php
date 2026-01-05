<?php

namespace App\Notifications;

use App\Models\LocationPendingJoin;
use App\Models\NotificationPreference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LocationMemberInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public LocationPendingJoin $invitation)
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
        // For anonymous notifications (non-users), always send email
        if (!$notifiable instanceof \App\Models\User) {
            return ['mail'];
        }

        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'member_invitation', $this->invitation->location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'member_invitation', $this->invitation->location, 'email')) {
            $channels[] = 'mail';
        }

        // Always include email for invitations if no preferences set
        if (empty($channels)) {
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
            'owner' => 'Owner',
            'co_owner' => 'Co-Owner',
            'admin' => 'Admin',
            'inventory_manager' => 'Inventory Manager',
            'member' => 'Member',
        ];

        $roleLabel = $roleLabels[$this->invitation->role] ?? $this->invitation->role;

        $mail = (new MailMessage)
            ->subject("You've been invited to join {$this->invitation->location->name}")
            ->greeting('Hello!')
            ->line("{$this->invitation->invitedBy->name} has invited you to join {$this->invitation->location->name} as a {$roleLabel}.");

        if ($this->invitation->custom_message) {
            $mail->line('Message from the inviter:')
                ->line("\"{$this->invitation->custom_message}\"");
        }

        $mail->action('Accept Invitation', $this->invitation->getInvitationUrl())
            ->line("This invitation will expire on {$this->invitation->expires_at->format('F j, Y')}.")
            ->line('If you did not expect this invitation, you can safely ignore this email.');

        return $mail;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'member_invitation',
            'title' => 'Location Invitation',
            'invitation_id' => $this->invitation->id,
            'location_id' => $this->invitation->location_id,
            'location_name' => $this->invitation->location->name,
            'invited_by_id' => $this->invitation->invited_by_user_id,
            'invited_by_name' => $this->invitation->invitedBy->name,
            'role' => $this->invitation->role,
            'message' => "You've been invited to join {$this->invitation->location->name}",
            'url' => $this->invitation->getInvitationUrl(),
        ];
    }
}

