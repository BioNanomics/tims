<?php

namespace App\Services;

use App\Models\ShoppingListItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BomImportService
{
    /**
     * Bulk import shopping list items from BOM data.
     *
     * @param array $items Array of items to import
     * @param int $locationId Location ID
     * @param int $userId User ID who is importing
     * @return array Result with count and session ID
     */
    public function bulkImport(array $items, int $locationId, int $userId): array
    {
        $importSessionId = (string) Str::uuid();
        $imported = [];

        DB::transaction(function () use ($items, $locationId, $userId, $importSessionId, &$imported) {
            foreach ($items as $itemData) {
                $imported[] = ShoppingListItem::create([
                    'location_id' => $locationId,
                    'item_id' => $itemData['item_id'] ?? null,
                    'item_name' => $itemData['item_name'],
                    'quantity' => $itemData['quantity'],
                    'vendor_id' => $itemData['vendor_id'] ?? null,
                    'product_url' => $itemData['product_url'] ?? null,
                    'notes' => $itemData['notes'] ?? null,
                    'added_by' => $userId,
                    'import_session_id' => $importSessionId,
                    'bom_sku' => $itemData['bom_sku'] ?? null,
                    'bom_description' => $itemData['bom_description'] ?? null,
                ]);
            }
        });

        return [
            'count' => count($imported),
            'session_id' => $importSessionId,
            'items' => $imported,
        ];
    }
}

