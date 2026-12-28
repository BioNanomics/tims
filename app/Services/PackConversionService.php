<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\TransferItem;
use App\Models\User;
use App\Support\UnitPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Converts an item that has been counted in packs (one "unit" in TIMS = one pack of N) to the
 * pack-size model, where stock is always counted in single units and the pack size lives on the
 * item's vendor link (item_vendor.pack_size).
 *
 * Everything that holds a quantity or a unit price for the item changes together, in one
 * transaction: stock (item-wide and per storage location), restock thresholds, cost and price,
 * open shopping list lines and lines on open purchase orders. Completed transfers, received
 * orders, stock movements and history keep their original numbers; the history entry written
 * here records the factor so they stay readable.
 *
 * Items with stock in flight (open checkouts, pending or approved transfers) are refused: those
 * rows record quantities that are settled later, so they must be finished or cancelled first.
 */
class PackConversionService
{
    public const HISTORY_EVENT = 'converted_to_units';

    private const OPEN_ORDER_STATUSES = ['draft', 'ordered', 'partially_received'];

    private const OPEN_TRANSFER_STATUSES = ['pending', 'approved'];

    /**
     * Work out what converting an item would change, and what (if anything) stands in the way.
     *
     * @param  int[]|null  $vendorIds  Vendor links to set the pack size on; null = every vendor linked to the item
     * @param  int|null  $onlyLocationId  Refuse items that don't belong to this location
     * @return array{item: Item, pack_size: int, blockers: string[], warnings: string[], changes: array<string, mixed>}
     */
    public function plan(Item $item, int $packSize, ?array $vendorIds = null, bool $allowRounding = false, ?int $onlyLocationId = null): array
    {
        $blockers = [];
        $warnings = [];

        if ($onlyLocationId !== null && (int) $item->location_id !== $onlyLocationId) {
            $blockers[] = "Belongs to location #{$item->location_id}, not location #{$onlyLocationId} that this run is limited to.";
        }

        if ($packSize < 2) {
            $blockers[] = 'Pack size must be at least 2 (1 means the item is already sold individually).';
        }

        if ($item->trashed()) {
            $blockers[] = 'Item is deleted.';
        }

        $item->loadMissing(['vendors', 'storageLocations']);

        $linkedVendorIds = $item->vendors->pluck('id')->all();
        $targetVendorIds = $vendorIds === null ? $linkedVendorIds : array_values(array_map('intval', $vendorIds));

        foreach (array_diff($targetVendorIds, $linkedVendorIds) as $missingVendorId) {
            $blockers[] = "Vendor #{$missingVendorId} is not linked to this item.";
        }

        $alreadyPacked = $item->vendors->filter(fn ($vendor) => (int) ($vendor->pivot->pack_size ?? 1) > 1);
        if ($alreadyPacked->isNotEmpty()) {
            $blockers[] = 'Already has a pack size set ('
                .$alreadyPacked->map(fn ($vendor) => "{$vendor->name}: {$vendor->pivot->pack_size}")->implode(', ')
                .'), so its stock may already be in single units.';
        }

        // The vendor pack size can't show this for an item with no vendor link, so check the history
        // too: converting twice would multiply the stock twice.
        if (ItemHistory::where('item_id', $item->id)->where('event_type', self::HISTORY_EVENT)->exists()) {
            $blockers[] = 'Already converted to single units (see its history).';
        }

        if ($targetVendorIds === []) {
            $warnings[] = 'No vendor linked, so the pack size will not be stored anywhere; only counts and prices change.';
        }

        $openCheckouts = ItemCheckout::where('item_id', $item->id)->whereNull('returned_at')->count();
        if ($openCheckouts > 0) {
            $blockers[] = "{$openCheckouts} open checkout(s). Check them in first.";
        }

        $openTransferLines = TransferItem::query()
            ->where(fn ($q) => $q->where('source_item_id', $item->id)
                ->orWhere('destination_item_id', $item->id)
                ->orWhere('merge_with_item_id', $item->id))
            ->whereHas('transfer', fn ($q) => $q->whereIn('status', self::OPEN_TRANSFER_STATUSES))
            ->with('transfer:id,status')
            ->get();
        if ($openTransferLines->isNotEmpty()) {
            $transferIds = $openTransferLines->pluck('transfer_id')->unique()->map(fn ($id) => "#{$id}")->implode(', ');
            $blockers[] = "On open transfer(s) {$transferIds}. Complete or cancel them first.";
        }

        $money = [];
        foreach (['price', 'cost'] as $field) {
            $money[$field] = $this->convertMoney($item->{$field}, $packSize, $field, $allowRounding, $blockers, $warnings);
        }

        $shoppingListLines = ShoppingListItem::where('item_id', $item->id)->get();

        $orderLines = PurchaseOrderItem::query()
            ->where('item_id', $item->id)
            ->whereHas('purchaseOrder', fn ($q) => $q->whereIn('status', self::OPEN_ORDER_STATUSES))
            ->with('purchaseOrder:id,vendor_id')
            ->get();
        // Linked vendors left out with --vendor keep selling singles, so their lines do too.
        $singlesVendorIds = array_diff($linkedVendorIds, $targetVendorIds);
        $orderLineChanges = [];
        foreach ($orderLines as $line) {
            if ((int) $line->pack_size > 1) {
                $blockers[] = "Purchase order line #{$line->id} already has a pack size of {$line->pack_size}.";

                continue;
            }

            $soldInSingles = in_array($line->purchaseOrder->vendor_id, $singlesVendorIds, true);

            $orderLineChanges[] = [
                'id' => $line->id,
                'purchase_order_id' => $line->purchase_order_id,
                'quantity_ordered' => [$line->quantity_ordered, $line->quantity_ordered * $packSize],
                'quantity_received' => [$line->quantity_received, $line->quantity_received * $packSize],
                'packs_ordered' => [$line->packs_ordered, $soldInSingles ? $line->quantity_ordered * $packSize : $line->quantity_ordered],
                'pack_size' => [(int) $line->pack_size, $soldInSingles ? 1 : $packSize],
                'unit_cost' => $this->convertMoney($line->unit_cost, $packSize, "PO line #{$line->id} unit cost", $allowRounding, $blockers, $warnings),
            ];
        }

        $changes = [
            'quantity_on_hand' => [$item->quantity_on_hand, $item->quantity_on_hand * $packSize],
            'restock_threshold' => [$item->restock_threshold, $item->restock_threshold === null ? null : $item->restock_threshold * $packSize],
            'price' => $money['price'],
            'cost' => $money['cost'],
            'storage_locations' => $item->storageLocations->map(fn ($storageLocation) => [
                'storage_location_id' => $storageLocation->id,
                'name' => $storageLocation->name,
                'quantity' => [(int) $storageLocation->pivot->quantity, (int) $storageLocation->pivot->quantity * $packSize],
                'restock_threshold' => [
                    $storageLocation->pivot->restock_threshold,
                    $storageLocation->pivot->restock_threshold === null ? null : (int) $storageLocation->pivot->restock_threshold * $packSize,
                ],
            ])->values()->all(),
            'vendor_ids' => $targetVendorIds,
            'shopping_list_lines' => $shoppingListLines->map(fn (ShoppingListItem $line) => [
                'id' => $line->id,
                'quantity' => [$line->quantity, $line->quantity * $packSize],
            ])->all(),
            'purchase_order_lines' => $orderLineChanges,
        ];

        return [
            'item' => $item,
            'pack_size' => $packSize,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'changes' => $changes,
        ];
    }

    /**
     * Apply a plan from plan(). Re-plans under a row lock so nothing that changed since the
     * preview is applied blindly; returns the fresh plan (with blockers, if any, and nothing
     * applied) so the caller can report it.
     *
     * @param  int[]|null  $vendorIds
     * @return array{applied: bool, plan: array<string, mixed>}
     */
    public function apply(Item $item, int $packSize, ?array $vendorIds, bool $allowRounding, ?User $user, ?string $backupFile = null, ?int $onlyLocationId = null): array
    {
        return DB::transaction(function () use ($item, $packSize, $vendorIds, $allowRounding, $user, $backupFile, $onlyLocationId) {
            $locked = Item::withTrashed()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $plan = $this->plan($locked, $packSize, $vendorIds, $allowRounding, $onlyLocationId);

            if ($plan['blockers'] !== []) {
                return ['applied' => false, 'plan' => $plan];
            }

            $changes = $plan['changes'];

            if ($backupFile !== null) {
                $this->backup($backupFile, $locked, $plan);
            }

            // Direct updates: this is a change of unit, not a stock movement, so it must not write
            // StockMovement rows or trigger low-stock alerts (thresholds scale with the stock).
            DB::table('items')->where('id', $locked->id)->update([
                'quantity_on_hand' => $changes['quantity_on_hand'][1],
                'restock_threshold' => $changes['restock_threshold'][1],
                'price' => $changes['price'][1],
                'cost' => $changes['cost'][1],
                'updated_at' => now(),
            ]);

            foreach ($changes['storage_locations'] as $row) {
                DB::table('item_storage_location')
                    ->where('item_id', $locked->id)
                    ->where('storage_location_id', $row['storage_location_id'])
                    ->update([
                        'quantity' => $row['quantity'][1],
                        'restock_threshold' => $row['restock_threshold'][1],
                        'updated_at' => now(),
                    ]);
            }

            if ($changes['vendor_ids'] !== []) {
                DB::table('item_vendor')
                    ->where('item_id', $locked->id)
                    ->whereIn('vendor_id', $changes['vendor_ids'])
                    ->update(['pack_size' => $packSize, 'updated_at' => now()]);
            }

            foreach ($changes['shopping_list_lines'] as $line) {
                DB::table('shopping_list_items')->where('id', $line['id'])->update([
                    'quantity' => $line['quantity'][1],
                    'updated_at' => now(),
                ]);
            }

            foreach ($changes['purchase_order_lines'] as $line) {
                DB::table('purchase_order_items')->where('id', $line['id'])->update([
                    'quantity_ordered' => $line['quantity_ordered'][1],
                    'quantity_received' => $line['quantity_received'][1],
                    'packs_ordered' => $line['packs_ordered'][1],
                    'pack_size' => $line['pack_size'][1],
                    'unit_cost' => $line['unit_cost'][1],
                    'updated_at' => now(),
                ]);
            }

            ItemHistory::log(
                $locked,
                self::HISTORY_EVENT,
                $user,
                null,
                "Converted from packs of {$packSize} to single units: on hand {$changes['quantity_on_hand'][0]} → {$changes['quantity_on_hand'][1]}"
                    .' (entries before this one count packs).',
                [
                    'pack_size' => $packSize,
                    'before' => [
                        'quantity_on_hand' => $changes['quantity_on_hand'][0],
                        'restock_threshold' => $changes['restock_threshold'][0],
                        'price' => $changes['price'][0],
                        'cost' => $changes['cost'][0],
                    ],
                    'after' => [
                        'quantity_on_hand' => $changes['quantity_on_hand'][1],
                        'restock_threshold' => $changes['restock_threshold'][1],
                        'price' => $changes['price'][1],
                        'cost' => $changes['cost'][1],
                    ],
                    'vendor_ids' => $changes['vendor_ids'],
                    'shopping_list_item_ids' => array_column($changes['shopping_list_lines'], 'id'),
                    'purchase_order_item_ids' => array_column($changes['purchase_order_lines'], 'id'),
                ]
            );

            return ['applied' => true, 'plan' => $plan];
        });
    }

    /**
     * A per-pack amount as a per-unit amount, rounded to the 4 decimals the column holds. That
     * can leave a pack a fraction of a cent off, which disappears when a total is rounded. Half a
     * cent or more per pack is a blocker unless rounding is allowed.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function convertMoney(mixed $perPack, int $packSize, string $label, bool $allowRounding, array &$blockers, array &$warnings): array
    {
        if ($perPack === null || $packSize < 1) {
            return [$perPack === null ? null : (string) $perPack, $perPack === null ? null : (string) $perPack];
        }

        // Whole ten-thousandths of a dollar, so the comparison below is exact.
        $scale = 10 ** UnitPrice::DECIMALS;
        $perPackScaled = (int) round(((float) $perPack) * $scale);
        $perUnitScaled = (int) round($perPackScaled / $packSize);
        $before = UnitPrice::format($perPackScaled / $scale);
        $after = UnitPrice::format($perUnitScaled / $scale);
        $drift = $perUnitScaled * $packSize - $perPackScaled;

        if (abs($drift) >= $scale / 200) {
            $message = sprintf(
                '%s: $%s per pack becomes $%s per unit, so a pack of %d adds up to $%s (%s$%s).',
                ucfirst($label),
                $before,
                $after,
                $packSize,
                UnitPrice::format($perUnitScaled * $packSize / $scale),
                $drift > 0 ? '+' : '-',
                UnitPrice::format(abs($drift) / $scale),
            );

            if ($allowRounding) {
                $warnings[] = $message;
            } else {
                $blockers[] = $message.' Unit prices are stored to 4 decimals; re-run with --allow-rounding to accept this.';
            }
        }

        return [$before, $after];
    }

    private function backup(string $backupFile, Item $item, array $plan): void
    {
        $line = json_encode([
            'converted_at' => now()->toIso8601String(),
            'item' => $item->only(['id', 'location_id', 'name', 'quantity_on_hand', 'restock_threshold', 'price', 'cost']),
            'pack_size' => $plan['pack_size'],
            'changes' => $plan['changes'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! Storage::disk('local')->append($backupFile, $line)) {
            throw new \RuntimeException("Could not write the backup file {$backupFile}");
        }
    }
}
