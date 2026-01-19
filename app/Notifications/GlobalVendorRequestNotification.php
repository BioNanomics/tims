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

class GlobalVendorRequestNotification extends Notification implements ShouldQueue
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

        // For system admin notifications, use global preferences (no location context)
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
        $requestingUser = $this->vendor->createdBy;
        $requestingLocation = $this->vendor->location;

        return (new MailMessage)
            ->subject("Global Vendor Request: {$this->vendor->name}")
            ->line("{$requestingUser->name} from {$requestingLocation->name} has requested global vendor status for \"{$this->vendor->name}\".")
            ->line('This vendor will be visible to all locations if approved.')
            ->action('Review Request', url('/admin/global-vendor-requests'))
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
            'type' => 'global_vendor_request',
            'title' => 'Global Vendor Request',
            'vendor_id' => $this->vendor->id,
            'vendor_name' => $this->vendor->name,
            'requesting_user_id' => $this->vendor->created_by_user_id,
            'requesting_user_name' => $this->vendor->createdBy->name,
            'requesting_location_id' => $this->vendor->location_id,
            'requesting_location_name' => $this->vendor->location?->name,
            'message' => "Global vendor request for \"{$this->vendor->name}\" from {$this->vendor->createdBy->name}",
            'url' => url('/admin/global-vendor-requests'),
        ];
    }
}

