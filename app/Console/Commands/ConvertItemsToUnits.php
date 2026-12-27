<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\Location;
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
 */
class ConvertItemsToUnits extends Command
{
    protected $signature = 'items:convert-to-units
                            {items?* : Item IDs to convert}
                            {--location= : Required. ID or exact name of the only location whose items may be converted}
                            {--pack-size= : Units per pack for the items given on the command line}
                            {--vendor=* : Only set the pack size on these vendor links (default: every vendor linked to the item)}
                            {--from-csv= : Candidates CSV from items:pack-candidates with decision and pack_size filled in}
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

        $plans = [];
        foreach ($requests as $itemId => $packSize) {
            $item = Item::withTrashed()->find($itemId);
            if (! $item) {
                $this->error("Item #{$itemId} not found.");

                return self::FAILURE;
            }
            $plans[] = $service->plan($item, $packSize, $vendorIds, $allowRounding, $location->id);
        }

        $this->table(
            ['Item', 'Location', 'Name', 'Pack', 'On hand', 'Cost', 'Price', 'List lines', 'PO lines', 'Status'],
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
                $plan['blockers'] === [] ? 'ready' : 'BLOCKED',
            ], $plans)
        );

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
        $this->newLine();
        $this->info(count($ready).' ready, '.$blockedCount.' blocked.');

        if ($isDryRun || $ready === []) {
            if ($isDryRun && $ready !== []) {
                $this->info('To convert the ready items, run again without --dry-run.');
            }

            return $blockedCount > 0 ? self::FAILURE : self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Convert the '.count($ready).' ready item(s)? Blocked items are skipped.', false)) {
            $this->info('Cancelled. Nothing was changed.');

            return self::SUCCESS;
        }

        $backupFile = 'pack-size-transition/conversions-'.now()->format('Ymd-His').'.jsonl';
        $this->info('Before/after values will be saved to '.Storage::disk('local')->path($backupFile));

        $converted = 0;
        $failed = 0;
        foreach ($ready as $plan) {
            $item = $plan['item'];
            try {
                $result = $service->apply($item, $plan['pack_size'], $vendorIds, $allowRounding, $user, $backupFile, $location->id);
                if ($result['applied']) {
                    $converted++;
                    $this->line("  ✅ #{$item->id} {$item->name}");
                } else {
                    $failed++;
                    $this->error("  ❌ #{$item->id} {$item->name} changed since the preview: ".implode(' ', $result['plan']['blockers']));
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error("  ❌ #{$item->id} {$item->name}: {$e->getMessage()}");
            }
        }

        $this->info("Converted {$converted} item(s)".($failed > 0 ? ", {$failed} failed" : '').($blockedCount > 0 ? ", {$blockedCount} skipped as blocked" : '').'.');

        return ($failed > 0 || $blockedCount > 0) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Item id => pack size, from the arguments or the CSV. Null after printing an error.
     *
     * @return array<int, int>|null
     */
    private function requests(): ?array
    {
        $csv = $this->option('from-csv');
        $ids = $this->argument('items') ?: [];

        if ($csv !== null && $ids !== []) {
            $this->error('Give item IDs or --from-csv, not both.');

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

            return collect($ids)->mapWithKeys(fn ($id) => [(int) $id => $packSize])->all();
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
            if (strtolower(trim($values['decision'])) !== 'convert') {
                continue;
            }

            $packSize = filter_var(trim($values['pack_size']), FILTER_VALIDATE_INT);
            if ($packSize === false || $packSize < 2) {
                fclose($handle);
                $this->error("Line {$line}: item {$values['item_id']} is marked convert but its pack_size \"{$values['pack_size']}\" is not a whole number of at least 2.");

                return null;
            }

            $requests[(int) $values['item_id']] = $packSize;
        }
        fclose($handle);

        return $requests;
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
