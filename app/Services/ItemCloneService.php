<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class ItemCloneService
{
    /**
     * Partner location IDs where the viewer may browse inventory (active trust + browsing granted).
     *
     * @return list<int>
     */
    public static function partnerLocationIdsWithInventoryBrowsing(Location $viewer): array
    {
        $viewerId = $viewer->id;
        $ids = [];

        $relationships = TrustRelationship::query()
            ->active()
            ->where(function ($q) use ($viewerId) {
                $q->where('requester_location_id', $viewerId)
                    ->orWhere('requested_location_id', $viewerId);
            })
            ->get();

        foreach ($relationships as $tr) {
            if (! $tr->allowsInventoryBrowsingBy($viewerId)) {
                continue;
            }
            $partnerId = (int) ($tr->requester_location_id === $viewerId
                ? $tr->requested_location_id
                : $tr->requester_location_id);
            $ids[] = $partnerId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Items visible for clone search:
     * - this location's existing inventory (for quick variant-based prefill),
     * - trusted partners (inventory browsing),
     * - items linked to an approved global vendor.
     */
    public function cloneableCatalogQuery(Location $destination): Builder
    {
        $partnerIds = self::partnerLocationIdsWithInventoryBrowsing($destination);
        $destId = $destination->id;

        return Item::query()
            ->where(function (Builder $q) use ($partnerIds, $destId) {
                $q->where('items.location_id', $destId);
                if ($partnerIds !== []) {
                    $q->orWhereIn('items.location_id', $partnerIds);
                }
                $q->orWhereHas('vendors', function (Builder $vq) {
                    $vq->where('vendors.is_global', true)
                        ->where(function (Builder $w) {
                            $w->whereNull('vendors.global_approval_status')
                                ->orWhere('vendors.global_approval_status', 'approved');
                        });
                });
            });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(Location $destination, string $query, int $limit = 25): array
    {
        $q = trim($query);
        if (strlen($q) < 2) {
            return [];
        }

        $partnerIds = self::partnerLocationIdsWithInventoryBrowsing($destination);
        $sanitized = trim((string) preg_replace('/["\'“”‘’`]+/u', ' ', $q));
        $queries = array_values(array_unique(array_filter([
            $q,
            $sanitized,
        ], fn ($v) => is_string($v) && strlen(trim($v)) >= 2)));

        $items = $this->cloneableCatalogQuery($destination)
            ->with([
                'location:id,name',
                'categories:id',
                'storageLocations:id',
                'vendors',
            ])
            ->where(function (Builder $w) use ($queries) {
                $first = true;
                foreach ($queries as $term) {
                    $like = '%'.strtolower($term).'%';
                    $method = $first ? 'where' : 'orWhere';
                    $w->{$method}(function (Builder $x) use ($like) {
                        $x->whereRaw('LOWER(items.name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(items.sku) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(items.notes) LIKE ?', [$like])
                            ->orWhereHas('vendors', function (Builder $vq) use ($like) {
                                $vq->whereRaw('LOWER(item_vendor.item_number) LIKE ?', [$like])
                                    ->orWhereRaw('LOWER(item_vendor.vendor_sku) LIKE ?', [$like]);
                            });
                    });
                    $first = false;
                }
            })
            ->orderBy('items.name')
            ->limit(min($limit, 50))
            ->get();

        $destId = (int) $destination->id;

        return $items->map(function (Item $item) use ($partnerIds, $destId) {
            $preferred = $item->vendors->first(fn (Vendor $v) => $v->pivot->preference === 'preferred')
                ?? $item->vendors->first();

            $visibility = (int) $item->location_id === $destId
                ? 'local'
                : (in_array((int) $item->location_id, $partnerIds, true) ? 'trusted' : 'global_vendor');

            $photoUrl = null;
            if ($item->photo_path && Storage::disk('public')->exists($item->photo_path)) {
                $photoUrl = Storage::disk('public')->url($item->photo_path);
            }

            return [
                'id' => $item->id,
                'location_id' => $item->location_id,
                'name' => $item->name,
                'sku' => $item->sku,
                'price' => $item->price,
                'cost' => $item->cost,
                'notes' => $item->notes,
                'consumable' => $item->consumable,
                'restock_threshold' => $item->restock_threshold,
                'quantity_on_hand' => $item->quantity_on_hand,
                'storage_location' => $item->storage_location,
                'storage_location_ids' => $item->storageLocations->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'category_ids' => $item->categories->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'custom_field_values' => $item->custom_field_values ?? [],
                'photo_url' => $photoUrl,
                'location_name' => $item->location?->name,
                'visibility' => $visibility,
                'vendor_id' => $preferred?->id,
                'vendor_name' => $preferred?->name,
                'item_number' => $preferred?->pivot?->item_number,
                'product_link' => $preferred?->pivot?->product_link,
                'vendor_sku' => $preferred?->pivot?->vendor_sku,
                'vendor_associations' => $item->vendors->map(fn (Vendor $vendor) => [
                    'vendor_id' => (int) $vendor->id,
                    'vendor_name' => $vendor->name,
                    'item_number' => $vendor->pivot?->item_number,
                    'vendor_sku' => $vendor->pivot?->vendor_sku,
                    'pack_size' => (int) ($vendor->pivot?->pack_size ?? 1),
                    'product_link' => $vendor->pivot?->product_link,
                    'preference' => $vendor->pivot?->preference,
                ])->values()->all(),
            ];
        })->all();
    }
}
