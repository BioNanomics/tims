<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\ItemHistory;
use App\Models\PurchaseOrderItem;
use App\Models\ShoppingListItem;
use App\Models\StorageLocation;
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
 * Items with stock in flight (open checkouts, pending or approved transfers, loans not returned
 * yet) are refused: those rows record quantities that are settled later, so they must be finished
 * or cancelled first.
 *
 * When the same part also exists as a singles item, planMerge() and applyMerge() convert the pack
 * item, move its stock and open lines onto the singles item and delete it, in one transaction.
 */
class PackConversionService
{
    public const HISTORY_EVENT = 'converted_to_units';

    public const MERGE_HISTORY_EVENT = 'pack_item_merged';

    private const NO_VENDOR_WARNING = 'No vendor linked, so the pack size will not be stored anywhere; only counts and prices change.';

    private const OPEN_ORDER_STATUSES = ['draft', 'ordered', 'partially_received'];

    private const OPEN_TRANSFER_STATUSES = ['pending', 'approved'];

    /**
     * Work out what converting an item would change, and what (if anything) stands in the way.
     *
     * @param  int[]|null  $vendorIds  Vendor links to set the pack size on; null = every vendor linked to the item
     * @param  int|null  $onlyLocationId  Refuse items that don't belong to this location
     * @param  bool  $forMerge  The item's own price and cost are about to be dropped, so rounding them is no reason to stop
     * @return array{item: Item, pack_size: int, blockers: string[], warnings: string[], changes: array<string, mixed>}
     */
    public function plan(Item $item, int $packSize, ?array $vendorIds = null, bool $allowRounding = false, ?int $onlyLocationId = null, bool $forMerge = false): array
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
            $warnings[] = self::NO_VENDOR_WARNING;
        }

        $openCheckouts = ItemCheckout::where('item_id', $item->id)->whereNull('returned_at')->count();
        if ($openCheckouts > 0) {
            $blockers[] = "{$openCheckouts} open checkout(s). Check them in first.";
        }

        $openTransferLines = TransferItem::query()
            ->where(fn ($q) => $q->where('source_item_id', $item->id)
                ->orWhere('destination_item_id', $item->id)
                ->orWhere('merge_with_item_id', $item->id)
                // Lines without a merge target of their own fall back to the transfer's.
                ->orWhereHas('transfer', fn ($q) => $q->where('merge_with_item_id', $item->id)))
            ->whereHas('transfer', fn ($q) => $q->whereIn('status', self::OPEN_TRANSFER_STATUSES))
            ->with('transfer:id,status')
            ->get();
        if ($openTransferLines->isNotEmpty()) {
            $transferIds = $openTransferLines->pluck('transfer_id')->unique()->map(fn ($id) => "#{$id}")->implode(', ');
            $blockers[] = "On open transfer(s) {$transferIds}. Complete or cancel them first.";
        }

        // A loan that is out was recorded in packs, and its return would add or remove that number.
        $openLoanLines = TransferItem::query()
            ->where(fn ($q) => $q->where('source_item_id', $item->id)
                ->orWhere('destination_item_id', $item->id))
            ->where('transfer_type', 'loan')
            ->whereNull('actual_return_at')
            ->whereHas('transfer', fn ($q) => $q->where('status', 'completed'))
            ->get();
        if ($openLoanLines->isNotEmpty()) {
            $transferIds = $openLoanLines->pluck('transfer_id')->unique()->map(fn ($id) => "#{$id}")->implode(', ');
            $blockers[] = "On loan through transfer(s) {$transferIds}. Return it first.";
        }

        $money = [];
        $droppedMessages = [];
        foreach (['price', 'cost'] as $field) {
            $money[$field] = $forMerge
                ? $this->convertMoney($item->{$field}, $packSize, $field, true, $droppedMessages, $droppedMessages)
                : $this->convertMoney($item->{$field}, $packSize, $field, $allowRounding, $blockers, $warnings);
        }

        $shoppingListLines = ShoppingListItem::where('item_id', $item->id)->get();

        // Other teams' lines requesting this item count in its units too.
        $trustedLines = ShoppingListItem::where('trusted_item_id', $item->id)->get();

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
            'trusted_shopping_list_lines' => $trustedLines->map(fn (ShoppingListItem $line) => [
                'id' => $line->id,
                'location_id' => $line->location_id,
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

            foreach ([...$changes['shopping_list_lines'], ...$changes['trusted_shopping_list_lines']] as $line) {
                DB::table('shopping_list_items')->where('id', $line['id'])->update([
                    'quantity' => $line['quantity'][1],
                    'updated_at' => now(),
                ]);
            }

            $this->updateOrderLines($changes['purchase_order_lines']);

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
     * Work out what merging a pack item into the singles item for the same part would change.
     * `item`, `pack_size`, `blockers`, `warnings` and `changes` are as in plan(), for the pack item;
     * `target` is the singles item and `target_changes` what happens to it.
     *
     * The singles item keeps its own name, price, cost and thresholds; only blanks are filled from
     * the pack item.
     *
     * @param  int[]|null  $vendorIds  The pack item's vendors that sell packs of this size. Null = its
     *                                 only vendor; with several vendors no missing pack size is set,
     *                                 because they may not all sell the same pack
     * @param  array{loose: StorageLocation, packs: StorageLocation}|null  $places  Start counting the singles item
     *                                                                              per storage location: what it has now at `loose`, the packs' units at `packs`
     * @return array<string, mixed>
     */
    public function planMerge(Item $item, Item $target, int $packSize, ?array $vendorIds = null, bool $allowRounding = false, ?int $onlyLocationId = null, ?array $places = null): array
    {
        $plan = $this->plan($item, $packSize, $vendorIds, $allowRounding, $onlyLocationId, forMerge: true);
        $blockers = $plan['blockers'];
        // The singles item has its own vendor links, so the pack item having none doesn't matter.
        $warnings = array_values(array_diff($plan['warnings'], [self::NO_VENDOR_WARNING]));
        $changes = $plan['changes'];

        $target->loadMissing(['vendors', 'storageLocations']);
        $label = "#{$target->id} {$target->name}";

        if ($target->is($item)) {
            $blockers[] = 'Cannot be merged into itself.';
        }
        if ($target->trashed()) {
            $blockers[] = "{$label} is deleted.";
        }
        if ((int) $target->location_id !== (int) $item->location_id) {
            $blockers[] = "{$label} belongs to another location.";
        }
        if ($item->quantity_on_hand < 0) {
            $blockers[] = "Has a negative count ({$item->quantity_on_hand}). Correct it first.";
        }

        [$perPack, $perUnit] = $changes['price'];
        if ($perUnit !== null && $target->price !== null) {
            $difference = abs((float) $perUnit - (float) $target->price);
            // The singles price may have been typed in rounded to the cent.
            if ($difference > 0.0055 && $difference > 0.05 * (float) $perUnit) {
                $warnings[] = "\${$perPack} for {$packSize} is \${$perUnit} each, but {$label} costs \$".UnitPrice::format($target->price)
                    .'. Check that both are the same part and that the pack size is right.';
            }
        }
        foreach (['price', 'cost'] as $field) {
            if ($target->{$field} === null) {
                $this->convertMoney($item->{$field}, $packSize, $field, true, $blockers, $warnings);
            }
        }
        if ($item->consumable !== $target->consumable) {
            $warnings[] = 'One of the two items is a consumable and the other is not.';
        }

        $units = $changes['quantity_on_hand'][1];
        $threshold = $target->restock_threshold ?? $changes['restock_threshold'][1];
        $targetChanges = [
            'quantity_on_hand' => [$target->quantity_on_hand, $target->quantity_on_hand + $units],
            // With places, each entry's threshold moves to its own storage location; item-wide only "all gone" is left.
            'restock_threshold' => [$target->restock_threshold, $places === null || $threshold === null ? $threshold : 0],
            'price' => [$target->price, $target->price ?? $changes['price'][1]],
            'cost' => [$target->cost, $target->cost ?? $changes['cost'][1]],
            'storage_location' => [$target->storage_location, $target->storage_location ?: $item->storage_location],
            'storage_locations' => $places === null
                ? $this->mergedStorageLocations($item, $target, $changes, $units, $blockers, $warnings)
                : $this->splitStorageLocations($item, $target, $changes, $units, $places, $blockers, $warnings),
            'vendor_links' => $this->mergedVendorLinks($item, $target, $packSize, $vendorIds, $warnings),
        ];

        if ($places !== null) {
            $targetChanges['quantity_split_by_location'] = [$target->quantity_split_by_location, true];
            $targetChanges['previous_storage_location_ids'] = $target->storageLocations->pluck('id')->all();
        } elseif ($changes['restock_threshold'][1] !== null && $target->restock_threshold !== null
            && $changes['restock_threshold'][1] !== $target->restock_threshold) {
            $warnings[] = "Restock threshold stays at {$target->restock_threshold}; the pack item's is {$changes['restock_threshold'][1]} in single units.";
        }
        if ($changes['shopping_list_lines'] !== [] && ShoppingListItem::where('item_id', $target->id)->exists()) {
            $warnings[] = "Both items are on the shopping list, so {$label} will have more than one line there.";
        }

        if ($target->quantity_split_by_location || $places !== null) {
            $received = array_filter($changes['purchase_order_lines'], fn (array $line) => $line['quantity_received'][1] > 0);
            if ($received !== []) {
                $orders = implode(', ', array_unique(array_map(fn (array $line) => "#{$line['purchase_order_id']}", $received)));
                $warnings[] = "Partly received on purchase order(s) {$orders}. Un-receiving after the merge can take the stock from the wrong storage location.";
            }
        }

        $dropped = array_keys(array_filter([
            'categories' => $item->categories->pluck('id')->diff($target->categories->pluck('id'))->isNotEmpty(),
            'notes' => filled($item->notes) && $item->notes !== $target->notes,
            'photo' => filled($item->photo_path) && blank($target->photo_path),
            'custom fields' => filled($item->custom_field_values) && $item->custom_field_values != $target->custom_field_values,
            'review flag' => $item->needs_review && ! $target->needs_review,
        ]));
        if ($dropped !== []) {
            $warnings[] = 'Stays with the deleted pack item: '.implode(', ', $dropped).'.';
        }

        return [
            'blockers' => $blockers,
            'warnings' => $warnings,
            'target' => $target,
            'target_changes' => $targetChanges,
        ] + $plan;
    }

    /**
     * Apply a plan from planMerge(), re-planned under row locks as in apply(). The stock leaves the
     * pack item and reaches the singles item through the normal Item methods, so items split by
     * storage location get their stock movements.
     *
     * @param  int[]|null  $vendorIds
     * @param  array{loose: StorageLocation, packs: StorageLocation}|null  $places
     * @return array{applied: bool, plan: array<string, mixed>}
     */
    public function applyMerge(Item $item, Item $target, int $packSize, ?array $vendorIds, bool $allowRounding, ?User $user, ?string $backupFile = null, ?int $onlyLocationId = null, ?array $places = null): array
    {
        return DB::transaction(function () use ($item, $target, $packSize, $vendorIds, $allowRounding, $user, $backupFile, $onlyLocationId, $places) {
            $locked = Item::withTrashed()->whereKey([$item->id, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $pack = $locked->get($item->id) ?? throw new \RuntimeException("Item #{$item->id} no longer exists.");
            $singles = $locked->get($target->id) ?? throw new \RuntimeException("Item #{$target->id} no longer exists.");

            if ($places !== null) {
                // They were loaded before the preview: one may have been deleted or made a robot since.
                $places = array_map(
                    fn (StorageLocation $place) => StorageLocation::whereKey($place->id)->lockForUpdate()->first()
                        ?? throw new \RuntimeException("Storage location #{$place->id} no longer exists."),
                    $places
                );
            }

            $plan = $this->planMerge($pack, $singles, $packSize, $vendorIds, $allowRounding, $onlyLocationId, $places);
            if ($plan['blockers'] !== []) {
                return ['applied' => false, 'plan' => $plan];
            }

            $changes = $plan['changes'];
            $targetChanges = $plan['target_changes'];
            [$packs, $units] = $changes['quantity_on_hand'];

            if ($backupFile !== null) {
                $this->backup($backupFile, $pack, $plan);
            }

            $reason = "Merged pack item #{$pack->id} into #{$singles->id} ({$packs} × {$packSize})";

            if ($pack->quantity_split_by_location) {
                foreach ($pack->storageLocations as $storageLocation) {
                    $pack->adjustLocationQuantity($storageLocation, -(int) $storageLocation->pivot->quantity, $reason);
                }
            } else {
                $pack->adjustQuantity(-$packs, $reason);
            }

            DB::table('items')->where('id', $singles->id)->update([
                'restock_threshold' => $targetChanges['restock_threshold'][1],
                'price' => $targetChanges['price'][1],
                'cost' => $targetChanges['cost'][1],
                'storage_location' => $targetChanges['storage_location'][1],
                'updated_at' => now(),
            ]);

            foreach ($targetChanges['vendor_links'] as $link) {
                DB::table('item_vendor')->updateOrInsert(
                    ['item_id' => $singles->id, 'vendor_id' => $link['vendor_id']],
                    $link['after'] + ['updated_at' => now()] + ($link['before'] === null ? ['created_at' => now()] : [])
                );
            }

            if ($places !== null) {
                $this->startCountingPerLocation($singles, $places['loose'], $user);
            }

            foreach ($targetChanges['storage_locations'] as $row) {
                DB::table('item_storage_location')->updateOrInsert(
                    ['item_id' => $singles->id, 'storage_location_id' => $row['storage_location_id']],
                    ['restock_threshold' => $row['restock_threshold'][1], 'updated_at' => now()]
                        + ($row['is_new'] ? ['quantity' => 0, 'created_at' => now()] : [])
                );
            }

            $singles->refresh();
            $singles->unsetRelation('storageLocations')->unsetRelation('vendors');

            if ($singles->quantity_split_by_location) {
                $storageLocations = StorageLocation::findMany(array_column($targetChanges['storage_locations'], 'storage_location_id'))->keyBy('id');
                foreach ($targetChanges['storage_locations'] as $row) {
                    $singles->adjustLocationQuantity($storageLocations[$row['storage_location_id']], $row['quantity'][1] - $row['quantity'][0], $reason);
                }
            } else {
                $singles->adjustQuantity($units, $reason);
            }
            if ($places !== null) {
                // The thresholds are new, so check them even when no packs were on hand to add.
                $singles->queueLowStockCheck();
            }

            foreach ($changes['shopping_list_lines'] as $line) {
                DB::table('shopping_list_items')->where('id', $line['id'])->update([
                    'item_id' => $singles->id,
                    'item_name' => $singles->name,
                    'quantity' => $line['quantity'][1],
                    'updated_at' => now(),
                ]);
            }

            foreach ($changes['trusted_shopping_list_lines'] as $line) {
                // A team has one line per trusted item, so add to its singles line if there is one.
                $existing = ShoppingListItem::where('location_id', $line['location_id'])->where('trusted_item_id', $singles->id)->first();
                if ($existing) {
                    $existing->increment('quantity', $line['quantity'][1]);
                    ShoppingListItem::whereKey($line['id'])->delete();
                } else {
                    ShoppingListItem::whereKey($line['id'])->update([
                        'trusted_item_id' => $singles->id,
                        'item_name' => $singles->name,
                        'quantity' => $line['quantity'][1],
                    ]);
                }
            }

            // The line keeps the name it was ordered under.
            $this->updateOrderLines($changes['purchase_order_lines'], $singles->id);

            $metadata = [
                'pack_item_id' => $pack->id,
                'singles_item_id' => $singles->id,
                'pack_size' => $packSize,
                'packs' => $packs,
                'units' => $units,
                'shopping_list_item_ids' => array_column($changes['shopping_list_lines'], 'id'),
                'purchase_order_item_ids' => array_column($changes['purchase_order_lines'], 'id'),
            ];
            ItemHistory::log($pack, self::MERGE_HISTORY_EVENT, $user, -$packs,
                "Merged into \"{$singles->name}\" (#{$singles->id}) and deleted: {$packs} × {$packSize} = {$units} single units.", $metadata);
            ItemHistory::log($singles, self::MERGE_HISTORY_EVENT, $user, $units,
                "Merged in \"{$pack->name}\" (#{$pack->id}): {$packs} × {$packSize} = {$units} single units, on hand {$targetChanges['quantity_on_hand'][0]} → {$targetChanges['quantity_on_hand'][1]}.", $metadata);

            $pack->delete();

            return ['applied' => true, 'plan' => $plan];
        });
    }

    /**
     * Where the pack item's stock goes on the singles item: one row per storage location to add
     * stock to or to link. Locations that are empty right now are linked too, with their threshold,
     * so their low-stock alerts carry on.
     *
     * @return array<int, array{storage_location_id: int, name: string, is_new: bool, quantity: array{0: int, 1: int}, restock_threshold: array{0: int|null, 1: int|null}}>
     */
    private function mergedStorageLocations(Item $item, Item $target, array $changes, int $units, array &$blockers, array &$warnings): array
    {
        $row = function (StorageLocation $storageLocation, int $add, ?int $threshold = null) use ($target) {
            $existing = $target->storageLocations->firstWhere('id', $storageLocation->id);
            $quantity = (int) ($existing?->pivot->quantity ?? 0);
            $current = $existing?->pivot->restock_threshold;
            $current = $current === null ? null : (int) $current;

            return [
                'storage_location_id' => $storageLocation->id,
                'name' => $storageLocation->name,
                'is_new' => $existing === null,
                'quantity' => [$quantity, $quantity + $add],
                'restock_threshold' => [$current, $current ?? $threshold],
            ];
        };

        if (! $target->quantity_split_by_location) {
            if ($item->quantity_split_by_location) {
                $warnings[] = "#{$target->id} doesn't keep stock per storage location, so the pack item's split between locations and any thresholds per location are lost.";
            }

            // Still link the places the packs are kept, so people can find them.
            return $item->storageLocations
                ->reject(fn (StorageLocation $storageLocation) => $target->storageLocations->contains('id', $storageLocation->id))
                ->map(fn (StorageLocation $storageLocation) => $row($storageLocation, 0))
                ->values()->all();
        }

        if ($item->quantity_split_by_location) {
            $rows = collect($changes['storage_locations'])
                ->map(fn (array $change) => $row(
                    $item->storageLocations->firstWhere('id', $change['storage_location_id']),
                    $change['quantity'][1],
                    $change['restock_threshold'][1]
                ))
                ->values()->all();

            $split = array_sum(array_map(fn (array $r) => $r['quantity'][1] - $r['quantity'][0], $rows));
            if ($split !== $units) {
                $blockers[] = "Its storage locations add up to {$split} single units, but {$units} are on hand. Correct the count first.";
            }

            return $rows;
        }

        $links = $item->storageLocations->map(fn (StorageLocation $storageLocation) => $row($storageLocation, 0))->keyBy('storage_location_id');
        if ($units <= 0) {
            return $links->values()->all();
        }

        $places = $item->storageLocations->reject(fn (StorageLocation $storageLocation) => $storageLocation->isRobot());
        $place = $places->count() === 1 ? $places->first() : $target->defaultReceivingStorageLocation();
        if ($place === null) {
            $blockers[] = "#{$target->id} keeps stock per storage location, but there is no location to put this stock in. Give the pack item one storage location first.";

            return [];
        }
        $warnings[] = "The {$units} units go to \"{$place->name}\" on #{$target->id}.";

        return $links->put($place->id, $row($place, $units))->values()->all();
    }

    /**
     * For a singles item that has had one count until now: what it has stays at the loose storage
     * location, the packs' units go to the other one, and each keeps the restock threshold of the
     * item it came from (the pack item's in single units). Other storage locations it was listed at
     * are dropped.
     *
     * @param  array{loose: StorageLocation, packs: StorageLocation}  $places
     * @return array<int, array{storage_location_id: int, name: string, is_new: bool, quantity: array{0: int, 1: int}, restock_threshold: array{0: int|null, 1: int|null}}>
     */
    private function splitStorageLocations(Item $item, Item $target, array $changes, int $units, array $places, array &$blockers, array &$warnings): array
    {
        ['loose' => $loose, 'packs' => $packs] = $places;

        if ($loose->is($packs)) {
            $blockers[] = 'The loose pieces and the packs need two different storage locations.';
        }
        foreach ($places as $place) {
            if ((int) $place->location_id !== (int) $target->location_id) {
                $blockers[] = "Storage location #{$place->id} {$place->path} belongs to another location.";
            }
            if ($place->isRobot()) {
                $blockers[] = "Storage location #{$place->id} {$place->path} is a robot.";
            }
        }
        foreach ([$item, $target] as $counted) {
            if ($counted->quantity_split_by_location) {
                $blockers[] = "#{$counted->id} {$counted->name} already keeps stock per storage location. Leave out the loose and pack locations for this one.";
            }
        }

        $dropped = $target->storageLocations->whereNotIn('id', [$loose->id, $packs->id]);
        if ($dropped->isNotEmpty()) {
            $warnings[] = "#{$target->id} is no longer listed at ".$dropped->pluck('path')->implode(', ').'.';
        }

        $openLines = $target->openOutgoingTransferLines()->with('transfer:id,status')->get()->groupBy('transfer.status');
        $listTransfers = fn ($lines) => $lines->pluck('transfer_id')->unique()->map(fn ($id) => "#{$id}")->implode(', ');
        if ($pendingLines = $openLines->get('pending')) {
            $pending = (int) $pendingLines->sum(fn (TransferItem $line) => $line->quantity_approved ?? $line->quantity);
            $warnings[] = "#{$target->id} is on pending transfer(s) {$listTransfers($pendingLines)}. Their {$pending} will come from {$loose->path}"
                .($pending > $target->quantity_on_hand ? ", which only has {$target->quantity_on_hand}." : '.');
        }
        if ($approvedLines = $openLines->get('approved')) {
            $warnings[] = "#{$target->id} is on approved transfer(s) {$listTransfers($approvedLines)}. Anything lent or sent back will count at {$loose->path}.";
        }

        $row = fn (StorageLocation $place, int $before, int $after, ?int $threshold, bool $isNew) => [
            'storage_location_id' => $place->id,
            'name' => $place->path,
            'is_new' => $isNew,
            'quantity' => [$before, $after],
            'restock_threshold' => [null, $threshold],
        ];

        return [
            // Not new: startCountingPerLocation() has put the loose stock there by the time this is saved.
            $row($loose, $target->quantity_on_hand, $target->quantity_on_hand, $target->restock_threshold, false),
            $row($packs, 0, $units, $changes['restock_threshold'][1], true),
        ];
    }

    /** Switch a single-count item to counting per storage location, with all of its stock at $home and nowhere else. */
    private function startCountingPerLocation(Item $item, StorageLocation $home, ?User $user): void
    {
        $before = $item->pivotQuantities();
        $quantity = (int) $item->quantity_on_hand;

        $item->storageLocations()->sync([$home->id => ['quantity' => $quantity]]);
        $item->update(['quantity_split_by_location' => true]);
        $item->unsetRelation('storageLocations');
        $item->assignUnlocatedCheckoutsTo($home);
        $item->assignOpenTransfersTo($home);

        ItemHistory::log($item, 'updated', $user, 0,
            "Now tracking quantity per storage location: {$quantity} at {$home->path}", [
                'quantity_split_by_location' => true,
                'storage_location_id' => $home->id,
                'previous_location_quantities' => $before,
            ]);
    }

    /**
     * The singles item's vendor links that change: vendors it doesn't have yet, and links that get
     * the pack size. A link that starts ordering packs also takes the pack item's part number and
     * product link, since the old ones may point at a single piece. Where the pack item has none, the
     * old one is kept with a warning.
     *
     * @return array<int, array{vendor_id: int, name: string, before: array<string, mixed>|null, after: array<string, mixed>}>
     */
    private function mergedVendorLinks(Item $item, Item $target, int $packSize, ?array $vendorIds, array &$warnings): array
    {
        $packVendorIds = $vendorIds !== null
            ? array_map('intval', $vendorIds)
            : ($item->vendors->count() === 1 ? [$item->vendors->first()->id] : []);
        $columns = ['item_number', 'vendor_sku', 'product_link', 'preference'];

        $links = [];
        $undecided = [];
        foreach ($item->vendors as $vendor) {
            $existing = $target->vendors->firstWhere('id', $vendor->id)?->pivot;
            $current = (int) ($existing?->pack_size ?? 1);
            $sellsPacks = in_array($vendor->id, $packVendorIds, true);

            if ($current > 1) {
                if ($sellsPacks && $current !== $packSize) {
                    $warnings[] = "#{$target->id} already has packs of {$current} from {$vendor->name}; that stays.";
                }

                continue;
            }
            if (! $sellsPacks && $vendorIds === null) {
                $undecided[] = "{$vendor->name} (#{$vendor->id})";
            }
            if ($existing !== null && ! $sellsPacks) {
                continue;
            }

            $before = $existing?->only([...$columns, 'pack_size']);
            $after = ['pack_size' => $sellsPacks ? $packSize : 1];
            foreach ($columns as $column) {
                $fromPack = $vendor->pivot->{$column};
                $after[$column] = $column === 'preference'
                    ? ($before[$column] ?? $fromPack)
                    : (filled($fromPack) ? $fromPack : ($before[$column] ?? null));
            }

            $kept = array_keys(array_filter(
                ['item number' => 'item_number', 'SKU' => 'vendor_sku', 'product link' => 'product_link'],
                fn (string $column) => $sellsPacks && blank($vendor->pivot->{$column}) && filled($before[$column] ?? null)
            ));
            if ($kept !== []) {
                $warnings[] = "{$vendor->name} gets packs of {$packSize} on #{$target->id}, but the pack item has no ".implode(' or ', $kept)
                    .' for it, so the singles item\'s stays. If that is for a single piece, orders will come up short: change it to the pack\'s.';
            }

            $links[] = ['vendor_id' => $vendor->id, 'name' => $vendor->name, 'before' => $before, 'after' => $after];
        }

        if ($undecided !== []) {
            $warnings[] = "#{$target->id} has no pack size for ".implode(' or ', $undecided)
                .", and the pack item lists several vendors, so none is set. Set it by hand, or name the vendors that sell packs of {$packSize} with --vendor.";
        }

        return $links;
    }

    /** @param  int|null  $moveToItemId  Also point the lines at this item */
    private function updateOrderLines(array $lines, ?int $moveToItemId = null): void
    {
        foreach ($lines as $line) {
            DB::table('purchase_order_items')->where('id', $line['id'])->update([
                'quantity_ordered' => $line['quantity_ordered'][1],
                'quantity_received' => $line['quantity_received'][1],
                'packs_ordered' => $line['packs_ordered'][1],
                'pack_size' => $line['pack_size'][1],
                'unit_cost' => $line['unit_cost'][1],
                'updated_at' => now(),
            ] + ($moveToItemId === null ? [] : ['item_id' => $moveToItemId]));
        }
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
        ] + (isset($plan['target']) ? [
            'merged_into' => $plan['target']->only(['id', 'name']),
            'merged_into_changes' => $plan['target_changes'],
        ] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! Storage::disk('local')->append($backupFile, $line)) {
            throw new \RuntimeException("Could not write the backup file {$backupFile}");
        }
    }
}
