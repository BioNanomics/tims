<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\PackConversionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Converts items that have been counted in packs to single units, for the move to vendor pack
 * sizes (#253). See docs/runbooks/pack-size-transition.md.
 *
 * Every run is limited to one location (`--location`, an ID or exact name). Items that belong to
 * any other location are refused, so a typo in a CSV or an ID can't convert another location's
 * inventory.
 *
 * Items come from the command line (`items:convert-to-units 12 34 --pack-size=25`) or from the
 * candidates CSV written by items:pack-candidates, filled in by hand (`--from-csv=...`: rows whose
 * `decision` is `convert` and whose `pack_size` is set). A live run appends each converted item's
 * before/after values to storage/app/private/pack-size-transition/conversions-<timestamp>.jsonl.
 *
 * When the same part also has a singles item, `--merge-into=<singles item ID>` (or `merge` rows with
 * `merge_into` set) moves the converted stock and open lines there and deletes the pack item.
 * Loose pieces and packs kept in different places stay apart with `--loose-at` and `--packs-at` (or
 * the `loose_at` and `packs_at` columns): the singles item then keeps its stock per storage location.
 */
class ConvertItemsToUnits extends Command
{
    protected $signature = 'items:convert-to-units
                            {items?* : Item IDs to convert}
                            {--location= : Required. ID or exact name of the only location whose items may be converted}
                            {--pack-size= : Units per pack for the items given on the command line}
                            {--merge-into= : ID of the singles item for the same part: move the stock there and delete the pack item}
                            {--loose-at= : With --merge-into: ID of the storage location where the singles are kept. Starts counting the singles item per storage location}
                            {--packs-at= : With --loose-at: ID of the storage location where the packs are kept}
                            {--vendor=* : Only set the pack size on these vendor links (default: every vendor linked to the item; when merging, its only vendor)}
                            {--from-csv= : Candidates CSV from items:pack-candidates with decision, pack_size and merge_into filled in}
                            {--allow-rounding : Accept per-unit prices that, rounded to 4 decimals, change what a pack adds up to}
                            {--dry-run : Show what would change without changing anything}
                            {--force : Do not ask for confirmation}
                            {--user-id= : User to attribute the history entries to}';

    protected $description = 'Convert items counted in packs to single units, setting the vendor pack size (pack size transition, #253)';

    public function handle(PackConversionService $service): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $allowRounding = (bool) $this->option('allow-rounding');
        $vendorIds = $this->option('vendor') ?: null;

        $user = null;
        if (($userId = $this->option('user-id')) !== null) {
            $user = User::find($userId);
            if (! $user) {
                $this->error("User ID {$userId} not found.");

                return self::FAILURE;
            }
        }

        $location = $this->resolveLocation($this->option('location'));
        if ($location === null) {
            return self::FAILURE;
        }

        $requests = $this->requests();
        if ($requests === null) {
            return self::FAILURE;
        }
        if ($requests === []) {
            $this->info('Nothing to convert.');

            return self::SUCCESS;
        }

        $this->info('=== Convert items to single units ('.($isDryRun ? 'DRY RUN' : 'LIVE')."): {$location->name} (#{$location->id}) ===");

        $places = $this->storageLocations($requests);
        if ($places === null) {
            return self::FAILURE;
        }

        $plans = [];
        foreach ($requests as $itemId => ['pack_size' => $packSize, 'merge_into' => $mergeInto]) {
            $item = Item::withTrashed()->find($itemId);
            if (! $item) {
                $this->error("Item #{$itemId} not found.");

                return self::FAILURE;
            }
            if ($mergeInto === null) {
                $plans[] = $service->plan($item, $packSize, $vendorIds, $allowRounding, $location->id);

                continue;
            }

            $target = Item::withTrashed()->find($mergeInto);
            if (! $target) {
                $this->error("Item #{$mergeInto}, to merge #{$itemId} into, not found.");

                return self::FAILURE;
            }
            $plan = $service->planMerge($item, $target, $packSize, $vendorIds, $allowRounding, $location->id, $places[$itemId] ?? null);
            $plan['places'] = $places[$itemId] ?? null;
            if (app(ListPackCandidates::class)->guessPackSize($target->name) !== null) {
                $plan['warnings'][] = "#{$target->id} {$target->name} looks like a pack itself. Its count must already be in single units.";
            }
            $sameTarget = array_filter($requests, fn (array $request) => $request['merge_into'] === $mergeInto);
            if (count($sameTarget) > 1) {
                $plan['warnings'][] = "Several items merge into #{$target->id}; its on-hand count here shows each merge on its own.";
            }
            $plans[] = $plan;
        }

        $this->table(
            ['Item', 'Location', 'Name', 'Pack', 'On hand', 'Cost', 'Price', 'List lines', 'PO lines', 'Merge into', 'Status'],
            array_map(fn (array $plan) => [
                $plan['item']->id,
                $plan['item']->location_id,
                $plan['item']->name,
                $plan['pack_size'],
                $this->arrow($plan['changes']['quantity_on_hand']),
                $this->arrow($plan['changes']['cost']),
                $this->arrow($plan['changes']['price']),
                count($plan['changes']['shopping_list_lines']),
                count($plan['changes']['purchase_order_lines']),
                isset($plan['target']) ? "#{$plan['target']->id} {$plan['target']->name}: ".$this->arrow($plan['target_changes']['quantity_on_hand']) : '',
                $plan['blockers'] === [] ? 'ready' : 'BLOCKED',
            ], $plans)
        );

        $split = array_filter($plans, fn (array $plan) => isset($plan['places']));
        if ($split !== []) {
            $this->info('Counted per storage location from now on:');
            $this->table(
                ['Item', 'Name', 'Loose at', 'Loose', 'Alert at', 'Packs at', 'In packs', 'Alert at'],
                array_map(function (array $plan) {
                    [$loose, $packs] = $plan['target_changes']['storage_locations'];

                    return [
                        $plan['target']->id, $plan['target']->name,
                        $loose['name'], $loose['quantity'][1], $loose['restock_threshold'][1] ?? '—',
                        $packs['name'], $packs['quantity'][1], $packs['restock_threshold'][1] ?? '—',
                    ];
                }, $split)
            );
        }

        $ready = array_filter($plans, fn (array $plan) => $plan['blockers'] === []);
        foreach ($plans as $plan) {
            foreach ($plan['blockers'] as $blocker) {
                $this->error("  #{$plan['item']->id} {$plan['item']->name}: {$blocker}");
            }
            foreach ($plan['warnings'] as $warning) {
                $this->warn("  #{$plan['item']->id} {$plan['item']->name}: {$warning}");
            }
        }

        $blockedCount = count($plans) - count($ready);
        $mergeCount = count(array_filter($ready, fn (array $plan) => isset($plan['target'])));
        $this->newLine();
        $this->info(count($ready).' ready, '.$blockedCount.' blocked.');

        if ($isDryRun || $ready === []) {
            if ($isDryRun && $ready !== []) {
                $this->info('To convert the ready items, run again without --dry-run.');
            }

            return $blockedCount > 0 ? self::FAILURE : self::SUCCESS;
        }

        $question = 'Convert the '.count($ready).' ready item(s)?'
            .($mergeCount > 0 ? " {$mergeCount} of them will be merged into another item and deleted." : '')
            .' Blocked items are skipped.';
        if (! $this->option('force') && ! $this->confirm($question, false)) {
            $this->info('Cancelled. Nothing was changed.');

            return self::SUCCESS;
        }

        $backupFile = 'pack-size-transition/conversions-'.now()->format('Ymd-His').'.jsonl';
        $this->info('Before/after values will be saved to '.Storage::disk('local')->path($backupFile));

        // Merging adds stock through the normal methods, which check for low stock. If a singles item
        // is still low, managers get one combined alert rather than one per item.
        [$converted, $failed] = Item::batchLowStockAlerts(
            $location,
            'pack size conversion',
            fn () => $this->applyPlans($service, $ready, $vendorIds, $allowRounding, $user, $backupFile, $location),
            $user
        );

        $this->info("Converted {$converted} item(s)".($failed > 0 ? ", {$failed} failed" : '').($blockedCount > 0 ? ", {$blockedCount} skipped as blocked" : '').'.');

        return ($failed > 0 || $blockedCount > 0) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $plans
     * @param  int[]|null  $vendorIds
     * @return array{0: int, 1: int} converted, failed
     */
    private function applyPlans(PackConversionService $service, array $plans, ?array $vendorIds, bool $allowRounding, ?User $user, string $backupFile, Location $location): array
    {
        $converted = 0;
        $failed = 0;
        foreach ($plans as $plan) {
            $item = $plan['item'];
            $target = $plan['target'] ?? null;
            try {
                $result = $target === null
                    ? $service->apply($item, $plan['pack_size'], $vendorIds, $allowRounding, $user, $backupFile, $location->id)
                    : $service->applyMerge($item, $target, $plan['pack_size'], $vendorIds, $allowRounding, $user, $backupFile, $location->id, $plan['places']);
                if ($result['applied']) {
                    $converted++;
                    $this->line("  ✅ #{$item->id} {$item->name}".($target === null ? '' : " → #{$target->id} {$target->name}"));
                } else {
                    $failed++;
                    $this->error("  ❌ #{$item->id} {$item->name} changed since the preview: ".implode(' ', $result['plan']['blockers']));
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error("  ❌ #{$item->id} {$item->name}: {$e->getMessage()}");
            }
        }

        return [$converted, $failed];
    }

    /**
     * What to convert, from the arguments or the CSV, by item ID. Null after printing an error.
     *
     * @return array<int, array{pack_size: int, merge_into: int|null, loose_at: string, packs_at: string}>|null
     */
    private function requests(): ?array
    {
        $csv = $this->option('from-csv');
        $ids = $this->argument('items') ?: [];

        if ($csv !== null && $ids !== []) {
            $this->error('Give item IDs or --from-csv, not both.');

            return null;
        }

        $mergeInto = $this->option('merge-into');
        if ($mergeInto !== null) {
            if ($csv !== null || count($ids) !== 1) {
                $this->error('--merge-into takes exactly one item ID. For several, use --from-csv with a merge_into column.');

                return null;
            }
            $mergeInto = filter_var($mergeInto, FILTER_VALIDATE_INT);
            if ($mergeInto === false || $mergeInto < 1) {
                $this->error('--merge-into must be an item ID.');

                return null;
            }
        }

        $looseAt = trim((string) $this->option('loose-at'));
        $packsAt = trim((string) $this->option('packs-at'));
        if (($looseAt !== '' || $packsAt !== '') && $mergeInto === null) {
            $this->error('--loose-at and --packs-at only work with --merge-into. For several items, use --from-csv with loose_at and packs_at columns.');

            return null;
        }

        if ($csv === null) {
            if ($ids === []) {
                $this->error('Give item IDs and --pack-size, or --from-csv.');

                return null;
            }

            $packSize = filter_var($this->option('pack-size'), FILTER_VALIDATE_INT);
            if ($packSize === false || $packSize < 2) {
                $this->error('--pack-size must be a whole number of at least 2.');

                return null;
            }

            return collect($ids)->mapWithKeys(fn ($id) => [(int) $id => ['pack_size' => $packSize, 'merge_into' => $mergeInto, 'loose_at' => $looseAt, 'packs_at' => $packsAt]])->all();
        }

        if (! is_readable($csv)) {
            $this->error("Cannot read {$csv}.");

            return null;
        }

        $handle = fopen($csv, 'r');
        // Excel's "CSV UTF-8" starts with a byte order mark, which would end up in the first header.
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($handle) ?: []);
        foreach (['item_id', 'decision', 'pack_size'] as $column) {
            if (! in_array($column, $header, true)) {
                fclose($handle);
                $this->error("The CSV has no {$column} column.");

                return null;
            }
        }

        $requests = [];
        $line = 1;
        while (($row = fgetcsv($handle)) !== false) {
            $line++;
            // Spreadsheets can leave trailing empty cells off a row, or add some.
            $extra = array_splice($row, count($header));
            if (trim(implode('', $extra)) !== '') {
                fclose($handle);
                $this->error("Line {$line}: has more columns than the header.");

                return null;
            }
            $values = array_combine($header, array_map('strval', array_pad($row, count($header), '')));
            $decision = strtolower(trim($values['decision']));
            if (! in_array($decision, ['convert', 'merge'], true)) {
                continue;
            }

            $packSize = filter_var(trim($values['pack_size']), FILTER_VALIDATE_INT);
            if ($packSize === false || $packSize < 2) {
                fclose($handle);
                $this->error("Line {$line}: item {$values['item_id']} is marked {$decision} but its pack_size \"{$values['pack_size']}\" is not a whole number of at least 2.");

                return null;
            }

            $mergeInto = null;
            if ($decision === 'merge') {
                $mergeInto = filter_var(trim($values['merge_into'] ?? ''), FILTER_VALIDATE_INT);
                if ($mergeInto === false || $mergeInto < 1) {
                    fclose($handle);
                    $this->error("Line {$line}: item {$values['item_id']} is marked merge but its merge_into is not the ID of the singles item to merge it into.");

                    return null;
                }
            }

            $itemId = (int) $values['item_id'];
            if (isset($requests[$itemId])) {
                fclose($handle);
                $this->error("Line {$line}: item {$itemId} is in the file more than once.");

                return null;
            }
            $requests[$itemId] = [
                'pack_size' => $packSize,
                'merge_into' => $mergeInto,
                'loose_at' => trim($values['loose_at'] ?? ''),
                'packs_at' => trim($values['packs_at'] ?? ''),
            ];
        }
        fclose($handle);

        foreach ($requests as $itemId => $request) {
            if ($request['merge_into'] !== null && $request['merge_into'] !== $itemId && isset($requests[$request['merge_into']])) {
                $this->error("Item {$itemId} is to be merged into item {$request['merge_into']}, which this file also converts or merges. Do that one in a run of its own first.");

                return null;
            }
        }

        return $requests;
    }

    /**
     * The storage locations each request names for its loose pieces and packs, by item ID (only
     * requests that name them). Null after printing an error.
     *
     * @param  array<int, array{pack_size: int, merge_into: int|null, loose_at: string, packs_at: string}>  $requests
     * @return array<int, array{loose: StorageLocation, packs: StorageLocation}>|null
     */
    private function storageLocations(array $requests): ?array
    {
        $places = [];
        $targetCounts = array_count_values(array_filter(array_column($requests, 'merge_into')));
        foreach ($requests as $itemId => $request) {
            $named = array_filter(['loose' => $request['loose_at'], 'packs' => $request['packs_at']], fn (string $id) => $id !== '');
            if ($named === []) {
                continue;
            }
            if (count($named) !== 2 || $request['merge_into'] === null) {
                $this->error("Item {$itemId}: give both the loose and the pack storage location, and only when merging.");

                return null;
            }
            if ($targetCounts[$request['merge_into']] > 1) {
                $this->error("Item {$itemId}: several items merge into {$request['merge_into']}, so it can't be split between storage locations in this run. Merge one of them first, then the others without storage locations.");

                return null;
            }
            foreach ($named as $key => $id) {
                $storageLocation = ctype_digit($id) ? StorageLocation::find((int) $id) : null;
                if ($storageLocation === null) {
                    $this->error("Item {$itemId}: storage location \"{$id}\" not found. Use its ID.");

                    return null;
                }
                $places[$itemId][$key] = $storageLocation;
            }
        }

        return $places;
    }

    private function resolveLocation(?string $value): ?Location
    {
        if ($value === null || trim($value) === '') {
            $this->error('--location is required: the ID or exact name of the location whose items to convert.');

            return null;
        }

        $value = trim($value);
        $matches = ctype_digit($value)
            ? Location::whereKey((int) $value)->get()
            : Location::where('name', $value)->get();

        if ($matches->count() > 1) {
            $this->error("More than one location is named \"{$value}\" (IDs ".$matches->pluck('id')->implode(', ').'). Use the ID.');

            return null;
        }
        if ($matches->isEmpty()) {
            $this->error("Location \"{$value}\" not found.");

            return null;
        }

        return $matches->first();
    }

    /** @param  array{0: mixed, 1: mixed}  $change */
    private function arrow(array $change): string
    {
        [$before, $after] = $change;

        return $before === null ? '—' : "{$before} → {$after}";
    }
}
