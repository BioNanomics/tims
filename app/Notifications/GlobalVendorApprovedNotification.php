<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\Vendor;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class GlobalVendorApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Vendor $vendor)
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

        // Use global preferences (no location context)
        if (NotificationPreference::shouldNotify($notifiable, 'global_vendor_approval', null, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'global_vendor_approval', null, 'email')) {
            $channels[] = 'mail';
        }

        // Default to database if no preferences set
        if (empty($channels)) {
            $channels[] = 'database';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $reviewer = $this->vendor->globalApprovalReviewedBy;
        $notes = $this->vendor->global_approval_notes;

        $message = (new MailMessage)
            ->subject("Global Vendor Approved: {$this->vendor->name}")
            ->line("Great news! Your request for \"{$this->vendor->name}\" to become a global vendor has been approved.")
            ->line('This vendor is now visible to all locations in the system.');

        if ($notes) {
            $message->line("Reviewer notes: {$notes}");
        }

        return $message
            ->action('View Vendor', url('/vendors/' . $this->vendor->id))
            ->line('Thank you for contributing to the vendor database!');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'global_vendor_approved',
            'title' => 'Global Vendor Approved',
            'vendor_id' => $this->vendor->id,
            'vendor_name' => $this->vendor->name,
            'reviewed_by_id' => $this->vendor->global_approval_reviewed_by,
            'reviewed_by_name' => $this->vendor->globalApprovalReviewedBy?->name,
            'notes' => $this->vendor->global_approval_notes,
            'message' => "Your global vendor request for \"{$this->vendor->name}\" has been approved!",
            'url' => url('/vendors/' . $this->vendor->id),
        ];
    }
}

