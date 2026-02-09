<?php

namespace App\Notifications;

use App\Models\Location;
use App\Models\NotificationPreference;
use App\Models\ShoppingListItem;
use App\Notifications\Concerns\HandlesNotificationFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class DailyShoppingListSummaryNotification extends Notification implements ShouldQueue
{
    use Queueable, HandlesNotificationFailures, SerializesModels;

    /**
     * Create a new notification instance.
     *
     * Memory optimization: Store only IDs instead of full Collection to reduce
     * serialized queue payload size and prevent memory leaks.
     *
     * @param int $locationId The location ID for this summary
     * @param array $itemIds Array of shopping list item IDs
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
     * Get the shopping list items (lazy loaded when needed).
     */
    protected function getShoppingListItems(): Collection
    {
        return ShoppingListItem::whereIn('id', $this->itemIds)
            ->with(['vendor', 'addedBy'])
            ->get();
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

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_summary', $location, 'in_app')) {
            $channels[] = 'database';
        }

        if (NotificationPreference::shouldNotify($notifiable, 'shopping_list_summary', $location, 'email')) {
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
        $items = $this->getShoppingListItems();

        $message = (new MailMessage)
            ->subject('Daily Shopping List Summary: ' . $location->name)
            ->greeting('Daily Shopping List Summary')
            ->line('The following items at **' . $location->name . '** need to be ordered soon:');

        // Build mobile-responsive HTML table
        $tableHtml = $this->buildResponsiveTable($items);
        $message->line(new HtmlString($tableHtml));

        $message->action('View Shopping List', url('/locations/' . $location->id . '/shopping-list'))
            ->line('Please review and order these items as needed.');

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
        $html .= '<th style="padding: 12px 8px; text-align: center; font-weight: 600; color: #495057;">Quantity</th>';
        $html .= '<th style="padding: 12px 8px; text-align: left; font-weight: 600; color: #495057;">Needed By</th>';
        $html .= '<th style="padding: 12px 8px; text-align: left; font-weight: 600; color: #495057;">Status</th>';
        $html .= '<th style="padding: 12px 8px; text-align: left; font-weight: 600; color: #495057;">Vendor</th>';
        $html .= '</tr>';
        $html .= '</thead>';

        // Table body
        $html .= '<tbody>';
        foreach ($items as $item) {
            $status = $this->getItemStatus($item);
            $vendorName = $item->vendor?->name ?? 'N/A';
            $neededBy = $item->needed_by ? $item->needed_by->format('M d, Y') : 'N/A';

            // Determine status color
            $statusColor = '#6c757d'; // default gray
            if (str_contains($status, 'overdue')) {
                $statusColor = '#dc3545'; // red for overdue
            } elseif (str_contains($status, 'today')) {
                $statusColor = '#fd7e14'; // orange for due today
            } elseif (str_contains($status, 'Due in')) {
                $daysMatch = [];
                if (preg_match('/Due in (\d+)d/', $status, $daysMatch)) {
                    $days = (int)$daysMatch[1];
                    if ($days <= 3) {
                        $statusColor = '#ffc107'; // yellow for 1-3 days
                    }
                }
            }

            $html .= '<tr style="border-bottom: 1px solid #dee2e6;">';
            $html .= '<td style="padding: 12px 8px; color: #212529;">' . htmlspecialchars($item->item_name) . '</td>';
            $html .= '<td style="padding: 12px 8px; text-align: center; color: #212529; font-weight: 600;">' . $item->quantity . '</td>';
            $html .= '<td style="padding: 12px 8px; color: #6c757d;">' . htmlspecialchars($neededBy) . '</td>';
            $html .= '<td style="padding: 12px 8px; color: ' . $statusColor . '; font-weight: 600;">' . htmlspecialchars($status) . '</td>';
            $html .= '<td style="padding: 12px 8px; color: #6c757d;">' . htmlspecialchars($vendorName) . '</td>';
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
        $html .= '  th:nth-child(5), td:nth-child(5) { display: none; }'; // Hide Vendor on mobile
        $html .= '  th:nth-child(3), td:nth-child(3) { display: none; }'; // Hide Needed By on mobile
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
        $items = $this->getShoppingListItems();

        // Prepare items data for the notification
        $itemsData = $items->map(function ($item) use ($location) {
            return [
                'id' => $item->id,
                'item_name' => $item->item_name,
                'quantity' => $item->quantity,
                'needed_by' => $item->needed_by?->format('Y-m-d'),
                'status' => $this->getItemStatus($item),
                'vendor_name' => $item->vendor?->name,
                'url' => url('/locations/' . $location->id . '/shopping-list'),
            ];
        })->toArray();

        return [
            'type' => 'shopping_list_summary',
            'title' => 'Daily Shopping List Summary',
            'location_id' => $location->id,
            'location_name' => $location->name,
            'items_count' => $items->count(),
            'items' => $itemsData,
            'message' => sprintf(
                '%d items at %s need to be ordered',
                $items->count(),
                $location->name
            ),
            'url' => url('/locations/' . $location->id . '/shopping-list'),
        ];
    }

    /**
     * Get the status of a shopping list item (overdue or days until needed).
     */
    private function getItemStatus(ShoppingListItem $item): string
    {
        if (!$item->needed_by) {
            return 'No deadline';
        }

        $daysUntil = now()->diffInDays($item->needed_by, false);

        if ($daysUntil < 0) {
            $daysOverdue = abs($daysUntil);
            return $daysOverdue . 'd overdue';
        }

        if ($daysUntil == 0) {
            return 'Due today';
        }

        return 'Due in ' . $daysUntil . 'd';
    }
}

