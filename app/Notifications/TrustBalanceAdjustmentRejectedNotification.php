<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class TrustBalanceAdjustmentRejectedNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     */
    public function __construct(public TrustBalanceAdjustmentRequest $request)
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

        // Explicitly load the requesting location to ensure it's available when queued
        $requestingLocation = $this->request->requestedByLocation
            ?? \App\Models\Location::find($this->request->requested_by_location_id);

        if (NotificationPreference::shouldNotify($notifiable, 'trust_balance_adjustment', $requestingLocation, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'trust_balance_adjustment', $requestingLocation, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $counterpartyLocation = $this->request->getCounterpartyLocation();
        $counterpartyName = $counterpartyLocation?->name ?? 'Unknown Location';
        $typeLabel = $this->request->type === 'credit' ? 'Credit' : 'Debit';
        $amount = number_format($this->request->amount, 2);

        return (new MailMessage)
            ->subject("Trust Balance Adjustment Rejected by {$counterpartyName}")
            ->line("Your trust balance adjustment request has been rejected.")
            ->line("Amount: \${$amount}")
            ->line("Type: {$typeLabel}")
            ->line("Description: {$this->request->description}")
            ->action('View Trust Relationship', route('locations.trust-relationships.show', [
                'location' => $this->request->requested_by_location_id,
                'trustRelationship' => $this->request->trust_relationship_id
            ]))
            ->line('The balance has not been changed.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $counterpartyLocation = $this->request->getCounterpartyLocation();
        $counterpartyName = $counterpartyLocation?->name ?? 'Unknown Location';
        $counterpartyId = $counterpartyLocation?->id ?? null;
        $typeLabel = $this->request->type === 'credit' ? 'Credit' : 'Debit';

        return [
            'type' => 'trust_balance_adjustment_rejected',
            'title' => 'Trust Balance Adjustment Rejected',
            'request_id' => $this->request->id,
            'trust_relationship_id' => $this->request->trust_relationship_id,
            'amount' => $this->request->amount,
            'adjustment_type' => $this->request->type,
            'description' => $this->request->description,
            'counterparty_location_id' => $counterpartyId,
            'counterparty_location_name' => $counterpartyName,
            'message' => "{$typeLabel} adjustment for \${$this->request->amount} rejected by {$counterpartyName}",
            'url' => route('locations.trust-relationships.show', [
                'location' => $this->request->requested_by_location_id,
                'trustRelationship' => $this->request->trust_relationship_id
            ]),
        ];
    }
}
