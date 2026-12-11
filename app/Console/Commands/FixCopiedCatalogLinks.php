<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-off repair for items received through transfers before #335. Completing a transfer as a
 * new item used to copy the sender's categories, the sender's local vendors and every custom
 * field value onto the receiver's item, so the receiver could see another location's private
 * catalog. This removes those links the same way TransferService::copyCatalogLinks now avoids
 * them for new transfers.
 */
class FixCopiedCatalogLinks extends Command
{
    protected $signature = 'items:fix-copied-catalog-links
                            {--dry-run : Preview changes without applying them}
                            {--location-id= : Only fix items at this location}
                            {--user-id= : User ID to attribute the corrections to (default: none)}';

    protected $description = "Remove other locations' private categories, local vendors and custom field values that past transfers copied onto received items";

    /** @var array<int, Collection<int, Category>> Each location's own categories, keyed by location id */
    private array $categoriesByLocation = [];

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $locationId = $this->option('location-id');
        $userId = $this->option('user-id');

        $this->info('=== Fix Copied Catalog Links ('.($isDryRun ? 'DRY RUN' : 'LIVE').') ===');
        if ($isDryRun) {
            $this->warn('DRY RUN MODE: no changes will be made');
        }
        $this->newLine();

        $user = null;
        if ($userId !== null) {
            $user = User::find($userId);
            if (! $user) {
                $this->error("User ID {$userId} not found. Please specify a valid --user-id");

                return self::FAILURE;
            }
        }

        $query = Item::query()
            ->where(function (Builder $q) {
                $q->whereHas('categories', fn (Builder $c) => $c->whereColumn('categories.location_id', '!=', 'items.location_id'))
                    ->orWhereHas('vendors', fn (Builder $v) => $this->foreignLocalVendor($v));
            })
            ->with(['categories', 'vendors'])
            ->orderBy('id');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        $plans = [];
        $query->chunkById(200, function (Collection $items) use (&$plans) {
            foreach ($items as $item) {
                $plan = $this->plan($item);
                if ($plan !== null) {
                    $plans[] = $plan;
                }
            }
        });

        if ($plans === []) {
            $this->info('✅ No items carry another location\'s categories or vendors.');

            return self::SUCCESS;
        }

        $this->warn('Found '.count($plans).' item(s) to clean up:');
        $this->table(
            ['Item ID', 'Location', 'Item', 'Categories removed', 'Categories remapped', 'Vendors removed', 'Custom fields removed'],
            array_map(fn (array $plan) => [
                $plan['item']->id,
                $plan['item']->location_id,
                $plan['item']->name,
                $plan['removedCategories']->map(fn (Category $c) => "{$c->name} (#{$c->id}, loc {$c->location_id})")->implode(', ') ?: '—',
                collect($plan['remappedCategories'])->map(fn (array $r) => "{$r['from']->name} #{$r['from']->id} → #{$r['to']->id}")->implode(', ') ?: '—',
                $plan['removedVendors']->map(fn (Vendor $v) => "{$v->name} (#{$v->id}, loc {$v->location_id})")->implode(', ') ?: '—',
                implode(', ', $plan['removedFields']) ?: '—',
            ], $plans)
        );
        $this->newLine();

        if ($isDryRun) {
            $this->info('To apply these changes, run without --dry-run');

            return self::SUCCESS;
        }

        if (! $this->confirm('Do you want to apply these changes?', false)) {
            $this->info('Operation cancelled');

            return self::SUCCESS;
        }

        $fixed = 0;
        $failed = 0;
        foreach ($plans as $plan) {
            try {
                DB::transaction(fn () => $this->apply($plan, $user));
                $fixed++;
            } catch (\Throwable $e) {
                $failed++;
                $this->error("  ❌ Failed to fix item #{$plan['item']->id}: {$e->getMessage()}");
            }
        }

        $this->info("✅ Fixed {$fixed} item(s)".($failed > 0 ? ", {$failed} failed" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A vendor that is local to a location other than the item's. Global vendors (and pending
     * requests to make one global, which still belong to their location) are judged by
     * is_global, so an approved global vendor is always kept.
     */
    private function foreignLocalVendor(Builder $vendorQuery): Builder
    {
        return $vendorQuery->where('vendors.is_global', false)
            ->whereNotNull('vendors.location_id')
            ->whereColumn('vendors.location_id', '!=', 'items.location_id');
    }

    /**
     * Work out what to change on one item, or null when nothing needs to change.
     *
     * @return array{item: Item, removedCategories: Collection<int, Category>, remappedCategories: list<array{from: Category, to: Category}>, removedVendors: Collection<int, Vendor>, removedFields: list<string>, keptFieldValues: array<string, mixed>|null}|null
     */
    private function plan(Item $item): ?array
    {
        $itemLocationId = (int) $item->location_id;
        $ownByName = $this->ownCategoriesByName($itemLocationId);

        $kept = collect();
        $removed = collect();
        $remapped = [];
        foreach ($item->categories as $category) {
            if ($category->location_id === null || (int) $category->location_id === $itemLocationId) {
                $kept->push($category);

                continue;
            }

            // Same rule as TransferService::copyCatalogLinks: use the receiver's category of the
            // same name when there is exactly one, otherwise leave the item without it.
            $matches = $ownByName->get($this->normalize($category->name));
            if ($matches?->count() === 1) {
                $remapped[] = ['from' => $category, 'to' => $matches->first()];
                $kept->push($matches->first());
            } else {
                $removed->push($category);
            }
        }

        $removedVendors = $item->vendors
            ->filter(fn (Vendor $vendor) => ! $vendor->is_global
                && $vendor->location_id !== null
                && (int) $vendor->location_id !== $itemLocationId)
            ->values();

        // Custom field values are keyed by field name; keep only fields the remaining categories define.
        $allowedFields = $kept->flatMap(fn (Category $c) => collect($c->custom_fields ?? [])->pluck('name'))->unique()->all();
        $values = $item->custom_field_values ?? [];
        $removedFields = array_values(array_diff(array_keys($values), $allowedFields));
        $keptFieldValues = array_intersect_key($values, array_flip($allowedFields)) ?: null;

        if ($removed->isEmpty() && $remapped === [] && $removedVendors->isEmpty() && $removedFields === []) {
            return null;
        }

        return [
            'item' => $item,
            'removedCategories' => $removed,
            'remappedCategories' => $remapped,
            'removedVendors' => $removedVendors,
            'removedFields' => $removedFields,
            'keptFieldValues' => $keptFieldValues,
        ];
    }

    private function apply(array $plan, ?User $user): void
    {
        /** @var Item $item */
        $item = $plan['item'];

        $foreignCategoryIds = $plan['removedCategories']->pluck('id')
            ->merge(collect($plan['remappedCategories'])->map(fn (array $r) => $r['from']->id))
            ->all();
        if ($foreignCategoryIds !== []) {
            $item->categories()->detach($foreignCategoryIds);
        }
        $remapTargetIds = collect($plan['remappedCategories'])->map(fn (array $r) => $r['to']->id)->unique()->all();
        if ($remapTargetIds !== []) {
            $item->categories()->syncWithoutDetaching($remapTargetIds);
        }

        if ($plan['removedVendors']->isNotEmpty()) {
            $item->vendors()->detach($plan['removedVendors']->pluck('id')->all());
        }

        if ($plan['removedFields'] !== []) {
            $item->update(['custom_field_values' => $plan['keptFieldValues']]);
        }

        // The receiving location reads this entry, so it holds counts and ids only: never the
        // other location's category, vendor or field names.
        $categoryCount = count($foreignCategoryIds);
        $vendorCount = $plan['removedVendors']->count();
        $fieldCount = count($plan['removedFields']);
        $parts = array_filter([
            $categoryCount > 0
                ? $categoryCount.' '.($categoryCount === 1 ? 'category' : 'categories').' from another location'
                    .(count($remapTargetIds) > 0 ? ' ('.count($remapTargetIds).' replaced with this location\'s category of the same name)' : '')
                : null,
            $vendorCount > 0 ? $vendorCount.' '.($vendorCount === 1 ? 'vendor' : 'vendors').' from another location' : null,
            $fieldCount > 0 ? $fieldCount.' custom field '.($fieldCount === 1 ? 'value' : 'values').' not defined by this item\'s categories' : null,
        ]);

        ItemHistory::log(
            $item,
            'updated',
            $user,
            null,
            'System correction: removed '.implode('; ', $parts).', copied by a past transfer',
            [
                'correction' => true,
                'reason' => 'copied_catalog_links_cleanup',
                'removed_category_ids' => $plan['removedCategories']->pluck('id')->all(),
                'remapped_category_ids' => collect($plan['remappedCategories'])->map(fn (array $r) => ['from' => $r['from']->id, 'to' => $r['to']->id])->all(),
                'removed_vendor_ids' => $plan['removedVendors']->pluck('id')->all(),
                'removed_custom_field_count' => $fieldCount,
            ]
        );

        $this->info("  ✅ Fixed item #{$item->id}");
    }

    /** @return Collection<string, Collection<int, Category>> */
    private function ownCategoriesByName(int $locationId): Collection
    {
        return $this->categoriesByLocation[$locationId] ??= Category::where('location_id', $locationId)
            ->get(['id', 'name', 'location_id', 'custom_fields'])
            ->groupBy(fn (Category $category) => $this->normalize($category->name));
    }

    private function normalize(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
