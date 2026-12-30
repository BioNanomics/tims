<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\Location;
use App\Support\UnitPrice;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only first step of the pack size transition (#253): lists items whose name suggests they
 * are counted in packs (e.g. "Zip ties 100pk", "Bag of 50 rivets", "SHCS (25)"), with what's open
 * on them, as a CSV to review by hand. Fill in `decision` (convert / merge / leave) and
 * `pack_size` (and `merge_into` for merges), then feed the file to items:convert-to-units --from-csv.
 * `possible_merge_into` suggests items at the same location with the same name minus the pack count.
 *
 * Name matching is a starting point, not a verdict: it misses items named without a count and
 * flags some that are sold singly. Items already given a vendor pack size are left out.
 */
class ListPackCandidates extends Command
{
    protected $signature = 'items:pack-candidates
                            {--location= : Only list items at this location (ID or exact name)}
                            {--all : List every item with stock, not just names that look like packs}
                            {--output= : CSV path (default: storage/app/private/pack-size-transition/candidates-<timestamp>.csv)}';

    protected $description = 'List items that look like they are counted in packs, as a CSV to review before converting them (read-only)';

    /**
     * Patterns that suggest a count of units per item, each capturing the count.
     */
    private const PATTERNS = [
        '/\b(\d+)\s*-?\s*(?:pk|pks|pack|packs|pc|pcs|piece|pieces|ct|count)\b/i',
        '/\b(?:pack|bag|box|set|bundle|roll|case|tube|jar)\s+of\s+(\d+)\b/i',
        '/\b(?:qty|quantity)\s*[:=]?\s*(\d+)\b/i',
        '/\(\s*(\d+)\s*\)/',
        '/\b(\d+)\s*\/\s*(?:pk|pack|bag|box)\b/i',
    ];

    private const OPEN_ORDER_STATUSES = ['draft', 'ordered', 'partially_received'];

    private const OPEN_TRANSFER_STATUSES = ['pending', 'approved'];

    public function handle(): int
    {
        $locationId = null;
        if (($locationOption = $this->option('location')) !== null) {
            $locationOption = trim($locationOption);
            $matches = ctype_digit($locationOption)
                ? Location::whereKey((int) $locationOption)->get()
                : Location::where('name', $locationOption)->get();
            if ($matches->count() !== 1) {
                $this->error($matches->isEmpty()
                    ? "Location \"{$locationOption}\" not found."
                    : "More than one location is named \"{$locationOption}\" (IDs ".$matches->pluck('id')->implode(', ').'). Use the ID.');

                return self::FAILURE;
            }
            $locationId = $matches->first()->id;
        }
        $all = (bool) $this->option('all');

        $query = Item::query()
            ->with(['vendors:id,name', 'location:id,name'])
            ->whereDoesntHave('vendors', fn ($q) => $q->where('item_vendor.pack_size', '>', 1));

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }
        if ($all) {
            $query->where('quantity_on_hand', '>', 0);
        }

        // No orderBy on the query: chunkById pages by ID, and any other order makes it skip items.
        $candidates = collect();
        $query->chunkById(500, function (Collection $items) use (&$candidates, $all) {
            foreach ($items as $item) {
                $guess = $this->guessPackSize($item->name);
                if ($guess !== null || $all) {
                    $candidates->push([$item, $guess]);
                }
            }
        });

        if ($candidates->isEmpty()) {
            $this->info('No candidates found.');

            return self::SUCCESS;
        }

        $candidates = $candidates
            ->sort(fn ($a, $b) => [$a[0]->location_id, strtolower($a[0]->name)] <=> [$b[0]->location_id, strtolower($b[0]->name)])
            ->values();

        $ids = $candidates->map(fn ($c) => $c[0]->id)->all();
        $shoppingList = $this->countBy('shopping_list_items', 'item_id', $ids);
        $orderLines = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_orders.status', self::OPEN_ORDER_STATUSES)
            ->whereIn('purchase_order_items.item_id', $ids)
            ->groupBy('purchase_order_items.item_id')
            ->pluck(DB::raw('count(*)'), 'purchase_order_items.item_id');
        $checkouts = DB::table('item_checkouts')
            ->whereNull('returned_at')
            ->whereIn('item_id', $ids)
            ->groupBy('item_id')
            ->pluck(DB::raw('count(*)'), 'item_id');
        $transfers = $this->openTransferCounts($ids);

        $singles = $this->singlesByName($candidates->map(fn ($c) => $c[0]->location_id)->unique()->all());

        $path = $this->option('output')
            ?: Storage::disk('local')->path('pack-size-transition/candidates-'.now()->format('Ymd-His').'.csv');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $handle = fopen($path, 'w');
        fputcsv($handle, [
            'item_id', 'location_id', 'location', 'name', 'sku', 'quantity_on_hand', 'restock_threshold',
            'cost', 'price', 'vendors', 'guessed_pack_size', 'open_shopping_list_lines', 'open_po_lines',
            'open_checkouts', 'open_transfer_lines', 'possible_merge_into', 'decision', 'pack_size', 'merge_into', 'loose_at', 'packs_at', 'notes',
        ]);
        foreach ($candidates as [$item, $guess]) {
            fputcsv($handle, [
                $item->id,
                $item->location_id,
                $item->location?->name,
                $item->name,
                $item->sku,
                $item->quantity_on_hand,
                $item->restock_threshold,
                $item->cost === null ? null : UnitPrice::format($item->cost),
                $item->price === null ? null : UnitPrice::format($item->price),
                $item->vendors->pluck('name')->implode('; '),
                $guess,
                (int) ($shoppingList[$item->id] ?? 0),
                (int) ($orderLines[$item->id] ?? 0),
                (int) ($checkouts[$item->id] ?? 0),
                (int) ($transfers[$item->id] ?? 0),
                $guess === null ? '' : collect($singles[$item->location_id][$this->nameWithoutPack($item->name)] ?? [])
                    ->map(fn (Item $single) => "{$single->id} ({$single->quantity_on_hand} on hand)")
                    ->implode('; '),
                '',
                '',
                '',
                '',
                '',
                '',
            ]);
        }
        fclose($handle);

        $this->info("Wrote {$candidates->count()} candidate(s) to {$path}");
        $this->line('Fill in decision (convert / merge / leave) and pack_size, plus merge_into (an item ID) for merges, then run:');
        $this->line('  php artisan items:convert-to-units --location='.($locationId ?? '<location id>')." --from-csv={$path} --dry-run");

        return self::SUCCESS;
    }

    /** The count of units the name suggests, or null when it doesn't look like a pack. */
    public function guessPackSize(string $name): ?int
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $name, $matches) && (int) $matches[1] > 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    /** The name with the pack count taken out and spelling differences evened out, to compare items by. */
    private function nameWithoutPack(string $name): string
    {
        $name = preg_replace(self::PATTERNS, ' ', $name);
        $name = str_replace(['“', '”', '″', '’', '"', "'"], '', mb_strtolower($name));

        return trim(preg_replace('/[^\p{L}\p{N}.\/#]+/u', ' ', $name));
    }

    /**
     * Items whose name doesn't look like a pack. Items with a vendor pack size are included: a
     * singles item that is already set up is the one to merge into.
     *
     * @param  int[]  $locationIds
     * @return array<int, array<string, Item[]>> location id => name => items
     */
    private function singlesByName(array $locationIds): array
    {
        $singles = [];
        foreach (Item::query()->setEagerLoads([])->whereIn('location_id', $locationIds)->orderBy('id')->get(['id', 'location_id', 'name', 'quantity_on_hand']) as $item) {
            if ($this->guessPackSize($item->name) === null) {
                $singles[$item->location_id][$this->nameWithoutPack($item->name)][] = $item;
            }
        }

        return $singles;
    }

    /** @return Collection<int, int> */
    private function countBy(string $table, string $column, array $ids): Collection
    {
        return DB::table($table)->whereIn($column, $ids)->groupBy($column)->pluck(DB::raw('count(*)'), $column);
    }

    /** @return array<int, int> item id => open transfer lines touching it */
    private function openTransferCounts(array $ids): array
    {
        $counts = [];
        foreach (['source_item_id', 'destination_item_id', 'merge_with_item_id'] as $column) {
            $rows = DB::table('transfer_items')
                ->join('transfers', 'transfers.id', '=', 'transfer_items.transfer_id')
                ->whereIn('transfers.status', self::OPEN_TRANSFER_STATUSES)
                ->whereIn("transfer_items.{$column}", $ids)
                ->groupBy("transfer_items.{$column}")
                ->pluck(DB::raw('count(*)'), "transfer_items.{$column}");
            foreach ($rows as $itemId => $count) {
                $counts[$itemId] = ($counts[$itemId] ?? 0) + (int) $count;
            }
        }

        return $counts;
    }
}
