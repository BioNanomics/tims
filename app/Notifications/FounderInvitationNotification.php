<?php

namespace App\Notifications;

use App\Models\FounderInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email inviting someone new to sign up and create their team in TIMS (#256). Always sent
 * to an address with no account, so it's mail only.
 */
class FounderInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(public FounderInvitation $invitation)
    {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $inviter = $this->invitation->invitedBy?->name ?? 'A TIMS admin';

        $mail = (new MailMessage)
            ->subject("You've been invited to set up your team in TIMS")
            ->greeting('Hello!')
            ->line("{$inviter} has invited you to set up your team in TIMS, the inventory system for REFINERY teams.");

        if ($this->invitation->note) {
            $mail->line('Message from the admin:')
                ->line("\"{$this->invitation->note}\"");
        }

        return $mail->action('Create your account', $this->invitation->getInvitationUrl())
            ->line('After you create your account, you will set up your team.')
            ->line("This invitation will expire on {$this->invitation->expires_at->format('F j, Y')}.")
            ->line('If you did not expect this invitation, you can safely ignore this email.');
    }
}
