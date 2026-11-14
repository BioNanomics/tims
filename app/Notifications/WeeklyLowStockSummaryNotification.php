<?php

namespace App\Notifications;

use App\Models\Item;
use App\Models\Location;
use App\Models\NotificationPreference;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class WeeklyLowStockSummaryNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     *
     * Memory optimization: Store only IDs instead of full Collection to reduce
     * serialized queue payload size and prevent memory leaks.
     *
     * @param int $locationId The location ID for this summary
     * @param array $itemIds Array of item IDs that are low on stock
     */
    public function __construct(
        public int $locationId,
        public array $itemIds
    ) {
        //
    }

    /**
     * Get the location instance (lazy loaded when needed).
     */
    protected function getLocation(): Location
    {
        return Location::findOrFail($this->locationId);
    }

    /**
     * Get the low stock items (lazy loaded when needed).
     */
    protected function getLowStockItems(): Collection
    {
        return Item::whereIn('id', $this->itemIds)->get();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $location = $this->getLocation();
        $channels = [];

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_summary', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'low_stock_summary', $location, 'email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $location = $this->getLocation();
        $lowStockItems = $this->getLowStockItems();

        $message = (new MailMessage)
            ->subject('Weekly Low Stock Summary: ' . $location->name)
            ->greeting('Weekly Low Stock Summary')
            ->line('The following items at **' . $location->name . '** are currently below their restock thresholds:');

        // Build mobile-responsive HTML table
        $tableHtml = $this->buildResponsiveTable($lowStockItems);
        $message->line(new HtmlString($tableHtml));

        $message->action('View Inventory', url('/locations/' . $location->id . '/items'))
            ->line('Please review and restock these items as needed.');

        return $message;
    }

    /**
     * Build a mobile-responsive HTML table for email.
     */
    private function buildResponsiveTable(Collection $items): string
    {
        $html = '<div style="margin: 20px 0;">';
        $html .= '<table style="width: 100%; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 14px;">';

        // Table header
        $html .= '<thead>';
        $html .= '<tr style="background-color: #f8f9fa; border-bottom: 2px solid #dee2e6;">';
        $html .= '<th style="padding: 12px 8px; text-align: left; font-weight: 600; color: #495057;">Item Name</th>';
        $html .= '<th style="padding: 12px 8px; text-align: left; font-weight: 600; color: #495057;">SKU</th>';
        $html .= '<th style="padding: 12px 8px; text-align: center; font-weight: 600; color: #495057;">Current</th>';
        $html .= '<th style="padding: 12px 8px; text-align: center; font-weight: 600; color: #495057;">Threshold</th>';
        $html .= '<th style="padding: 12px 8px; text-align: center; font-weight: 600; color: #495057;">Days Low</th>';
        $html .= '</tr>';
        $html .= '</thead>';

        // Table body
        $html .= '<tbody>';
        foreach ($items as $item) {
            $daysLow = $this->calculateDaysLow($item);
            $sku = $item->sku ?? 'N/A';

            $html .= '<tr style="border-bottom: 1px solid #dee2e6;">';
            $lowLocations = $this->describeLowLocations($item);
            $html .= '<td style="padding: 12px 8px; color: #212529;">' . htmlspecialchars($item->name)
                . ($lowLocations !== '' ? '<br><span style="color: #6c757d; font-size: 12px;">Low at: ' . htmlspecialchars($lowLocations) . '</span>' : '')
                . '</td>';
            $html .= '<td style="padding: 12px 8px; color: #6c757d; font-family: monospace;">' . htmlspecialchars($sku) . '</td>';
            $html .= '<td style="padding: 12px 8px; text-align: center; color: #dc3545; font-weight: 600;">' . $item->spare_quantity . '</td>';
            $html .= '<td style="padding: 12px 8px; text-align: center; color: #6c757d;">' . $item->restock_threshold . '</td>';
            $html .= '<td style="padding: 12px 8px; text-align: center; color: #6c757d;">' . htmlspecialchars($daysLow) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody>';
        $html .= '</table>';
        $html .= '</div>';

        // Mobile-responsive styles using media query
        $html .= '<style type="text/css">';
        $html .= '@media only screen and (max-width: 600px) {';
        $html .= '  table { font-size: 12px !important; }';
        $html .= '  th, td { padding: 8px 4px !important; }';
        $html .= '  th:nth-child(2), td:nth-child(2) { display: none; }'; // Hide SKU on mobile
        $html .= '}';
        $html .= '</style>';

        return $html;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $location = $this->getLocation();
        $lowStockItems = $this->getLowStockItems();

        // Prepare items data for the notification
        $itemsData = $lowStockItems->map(function ($item) use ($location) {
            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity_on_hand' => $item->quantity_on_hand,
                'spare_quantity' => $item->spare_quantity,
                'restock_threshold' => $item->restock_threshold,
                'low_storage_locations' => $item->lowStockLocations()->map(fn ($storageLocation) => [
                    'id' => $storageLocation->id,
                    'path' => $storageLocation->path,
                    'quantity' => $item->lowStockQuantityAt($storageLocation),
                    'restock_threshold' => (int) $storageLocation->pivot->restock_threshold,
                ])->values()->all(),
                'days_low' => $this->calculateDaysLow($item),
                'url' => url('/locations/' . $location->id . '/items/' . $item->id),
            ];
        })->toArray();

        return [
            'type' => 'low_stock_summary',
            'title' => 'Weekly Low Stock Summary',
            'location_id' => $location->id,
            'location_name' => $location->name,
            'items_count' => $lowStockItems->count(),
            'items' => $itemsData,
            'message' => sprintf(
                '%d items at %s are below restock threshold',
                $lowStockItems->count(),
                $location->name
            ),
            'url' => url('/locations/' . $location->id . '/items'),
        ];
    }

    /**
     * "Pit (2/5), Backstock (0/10)" for the item's storage locations below their own thresholds.
     */
    private function describeLowLocations($item): string
    {
        return $item->lowStockLocations()
            ->map(fn ($storageLocation) => "{$storageLocation->path} ({$item->lowStockQuantityAt($storageLocation)}/{$storageLocation->pivot->restock_threshold})")
            ->implode(', ');
    }

    /**
     * Calculate how many days an item has been below threshold.
     */
    private function calculateDaysLow($item): string
    {
        if ($item->last_low_stock_notification_sent_at) {
            $days = now()->diffInDays($item->last_low_stock_notification_sent_at);
            return $days > 0 ? $days . 'd' : '<1d';
        }
        
        return 'Unknown';
    }
}

