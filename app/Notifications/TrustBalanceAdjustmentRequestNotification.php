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

class TrustBalanceAdjustmentRequestNotification extends Notification implements ShouldQueue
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

        // Explicitly load the trust relationship and locations to ensure they're available when queued
        $relationship = $this->request->trustRelationship ?? \App\Models\TrustRelationship::find($this->request->trust_relationship_id);

        if (!$relationship) {
            return [];
        }

        // Determine counterparty location based on who requested the adjustment
        if ($this->request->requested_by_location_id === $relationship->requester_location_id) {
            $counterpartyLocation = $relationship->requestedLocation ?? \App\Models\Location::find($relationship->requested_location_id);
        } else {
            $counterpartyLocation = $relationship->requesterLocation ?? \App\Models\Location::find($relationship->requester_location_id);
        }

        if (NotificationPreference::shouldNotify($notifiable, 'trust_balance_adjustment', $counterpartyLocation, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'trust_balance_adjustment', $counterpartyLocation, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $requestingLocation = $this->request->requestedByLocation;
        $requestingName = $requestingLocation?->name ?? 'Unknown Location';
        $typeLabel = $this->request->type === 'credit' ? 'Credit' : 'Debit';
        $amount = number_format($this->request->amount, 2);
        $counterpartyLocation = $this->request->getCounterpartyLocation();
        $counterpartyId = $counterpartyLocation?->id ?? $this->request->requested_by_location_id;

        return (new MailMessage)
            ->subject("Trust Balance Adjustment Request from {$requestingName}")
            ->line("{$requestingName} has requested a {$typeLabel} adjustment to your trust balance.")
            ->line("Amount: \${$amount}")
            ->line("Type: {$typeLabel}")
            ->line("Description: {$this->request->description}")
            ->action('Review Request', route('locations.trust-relationships.show', [
                'location' => $counterpartyId,
                'trustRelationship' => $this->request->trust_relationship_id
            ]))
            ->line('Please review and approve or reject this request.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $requestingLocation = $this->request->requestedByLocation;
        $requestingName = $requestingLocation?->name ?? 'Unknown Location';
        $typeLabel = $this->request->type === 'credit' ? 'Credit' : 'Debit';
        $counterpartyLocation = $this->request->getCounterpartyLocation();
        $counterpartyId = $counterpartyLocation?->id ?? $this->request->requested_by_location_id;

        return [
            'type' => 'trust_balance_adjustment_request',
            'title' => 'Trust Balance Adjustment Request',
            'request_id' => $this->request->id,
            'trust_relationship_id' => $this->request->trust_relationship_id,
            'amount' => $this->request->amount,
            'adjustment_type' => $this->request->type,
            'description' => $this->request->description,
            'requesting_location_id' => $this->request->requested_by_location_id,
            'requesting_location_name' => $requestingName,
            'message' => "{$typeLabel} adjustment request for \${$this->request->amount} from {$requestingName}",
            'url' => route('locations.trust-relationships.show', [
                'location' => $counterpartyId,
                'trustRelationship' => $this->request->trust_relationship_id
            ]),
        ];
    }
}
