<?php

namespace App\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * One low-stock alert listing every item (or item storage location) that went low during
 * a bulk operation such as an inventory count or bulk import. Delivered according to the
 * same "low_stock_immediate" preference as single-item alerts. Sent by
 * LowStockBatchNotifier.
 */
class LowStockBatchNotification extends Notification implements ShouldQueue
{
    use HandlesNotificationFailures, Queueable;

    /**
     * @param  array<int, array{item_id: int, item_name: string, sku: ?string, storage_location_id: ?int, storage_location_path: ?string, quantity: int, restock_threshold: ?int}>  $entries
     * @param  string  $context  e.g. "inventory count"
     */
    public function __construct(
        public int $locationId,
        public array $entries,
        public string $context,
        public ?string $actorName = null
    ) {
        //
    }

    protected function getLocation(): Location
    {
        return Location::findOrFail($this->locationId);
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $location = $this->getLocation();
        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_immediate', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_immediate', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $location = $this->getLocation();
        $count = count($this->entries);

        $message = (new MailMessage)
            ->subject("Low Stock Alert: {$count} ".($count === 1 ? 'item' : 'items')." after {$this->context}")
            ->line($this->summaryLine($location->name));

        $rows = '';
        foreach ($this->entries as $entry) {
            $where = $entry['storage_location_path'] !== null ? htmlspecialchars($entry['storage_location_path']) : 'In storage (all locations)';
            $rows .= '<tr style="border-bottom: 1px solid #dee2e6;">'
                .'<td style="padding: 8px;">'.htmlspecialchars($entry['item_name']).'</td>'
                .'<td style="padding: 8px; color: #6c757d;">'.$where.'</td>'
                .'<td style="padding: 8px; text-align: center; color: #dc3545; font-weight: 600;">'.$entry['quantity'].'</td>'
                .'<td style="padding: 8px; text-align: center;">'.$entry['restock_threshold'].'</td>'
                .'</tr>';
        }

        $table = '<table style="width: 100%; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 14px; margin: 16px 0;">'
            .'<thead><tr style="background-color: #f8f9fa; border-bottom: 2px solid #dee2e6;">'
            .'<th style="padding: 8px; text-align: left;">Item</th>'
            .'<th style="padding: 8px; text-align: left;">Where</th>'
            .'<th style="padding: 8px; text-align: center;">Qty</th>'
            .'<th style="padding: 8px; text-align: center;">Threshold</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table>';

        return $message
            ->line(new HtmlString($table))
            ->action('View Low Stock Items', url('/locations/'.$location->id.'/items?low_stock=1'))
            ->line('Please restock these items soon.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $location = $this->getLocation();

        return [
            'type' => 'low_stock_batch',
            'title' => 'Low Stock Alert',
            'location_id' => $location->id,
            'location_name' => $location->name,
            'context' => $this->context,
            'items_count' => count($this->entries),
            'items' => array_map(fn ($entry) => $entry + [
                'url' => url('/locations/'.$location->id.'/items/'.$entry['item_id']),
            ], $this->entries),
            'message' => $this->summaryLine($location->name),
            'url' => url('/locations/'.$location->id.'/items?low_stock=1'),
        ];
    }

    private function summaryLine(string $locationName): string
    {
        $count = count($this->entries);
        $by = $this->actorName ? " by {$this->actorName}" : '';

        return "{$count} low stock ".($count === 1 ? 'alert' : 'alerts')." at {$locationName} after {$this->context}{$by}.";
    }
}
