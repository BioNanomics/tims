<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
     * Items visible for clone search: trusted partners (inventory browsing) or any location’s items
     * linked to an approved global vendor. No per-item “public catalog” flag.
     */
    public function cloneableCatalogQuery(Location $destination): Builder
    {
        $partnerIds = self::partnerLocationIdsWithInventoryBrowsing($destination);
        $destId = $destination->id;

        return Item::query()
            ->where('items.location_id', '!=', $destId)
            ->where(function (Builder $q) use ($partnerIds) {
                if ($partnerIds !== []) {
                    $q->whereIn('items.location_id', $partnerIds);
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

    public function sourceItemIsCloneable(Item $source, Location $destination): bool
    {
        if ((int) $source->location_id === (int) $destination->id) {
            return false;
        }

        $partnerIds = self::partnerLocationIdsWithInventoryBrowsing($destination);
        if (in_array((int) $source->location_id, $partnerIds, true)) {
            return true;
        }

        return $source->vendors()
            ->where('vendors.is_global', true)
            ->where(function (Builder $w) {
                $w->whereNull('vendors.global_approval_status')
                    ->orWhere('vendors.global_approval_status', 'approved');
            })
            ->exists();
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
        $like = '%'.$q.'%';

        $items = $this->cloneableCatalogQuery($destination)
            ->with([
                'location:id,name',
                'vendors',
            ])
            ->where(function (Builder $w) use ($like) {
                $w->where('items.name', 'LIKE', $like)
                    ->orWhere('items.sku', 'LIKE', $like)
                    ->orWhere('items.notes', 'LIKE', $like)
                    ->orWhereHas('vendors', function (Builder $vq) use ($like) {
                        $vq->where('item_vendor.item_number', 'LIKE', $like)
                            ->orWhere('item_vendor.vendor_sku', 'LIKE', $like);
                    });
            })
            ->orderBy('items.name')
            ->limit(min($limit, 50))
            ->get();

        return $items->map(function (Item $item) use ($partnerIds) {
            $preferred = $item->vendors->first(fn (Vendor $v) => $v->pivot->preference === 'preferred')
                ?? $item->vendors->first();

            $visibility = in_array((int) $item->location_id, $partnerIds, true)
                ? 'trusted'
                : 'global_vendor';

            $photoUrl = null;
            if ($item->photo_path && Storage::disk('public')->exists($item->photo_path)) {
                $photoUrl = Storage::disk('public')->url($item->photo_path);
            }

            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'price' => $item->price,
                'cost' => $item->cost,
                'notes' => $item->notes,
                'consumable' => $item->consumable,
                'restock_threshold' => $item->restock_threshold,
                'quantity_on_hand' => $item->quantity_on_hand,
                'custom_field_values' => $item->custom_field_values ?? [],
                'photo_url' => $photoUrl,
                'location_name' => $item->location?->name,
                'visibility' => $visibility,
                'vendor_name' => $preferred?->name,
                'product_link' => $preferred?->pivot?->product_link,
                'vendor_sku' => $preferred?->pivot?->vendor_sku,
            ];
        })->all();
    }

    /**
     * @param  array<string, bool>  $options  copy_* flags (all boolean)
     */
    public function cloneItem(Item $source, Location $destination, array $options): Item
    {
        if (! $this->sourceItemIsCloneable($source, $destination)) {
            abort(403, 'This item cannot be cloned into your inventory.');
        }

        $source->loadMissing('vendors');

        $newPath = null;
        if (($options['copy_photo'] ?? true) && $source->photo_path) {
            $disk = Storage::disk('public');
            if ($disk->exists($source->photo_path)) {
                $ext = pathinfo($source->photo_path, PATHINFO_EXTENSION);
                $suffix = $ext !== '' ? '.'.$ext : '';
                $newPath = 'items/clone_'.Str::uuid().$suffix;
                $disk->copy($source->photo_path, $newPath);
            }
        }

        try {
            return DB::transaction(function () use ($source, $destination, $options, $newPath) {
                $name = ($options['copy_name'] ?? true)
                    ? $source->name
                    : ('Clone: '.Str::limit($source->name, 200));

                $customValues = ($options['copy_custom_field_values'] ?? true)
                    ? ($source->custom_field_values ?? [])
                    : [];

                $item = $destination->items()->create([
                    'name' => $name,
                    'sku' => ($options['copy_sku'] ?? true) ? $source->sku : null,
                    'price' => ($options['copy_price'] ?? true) ? $source->price : null,
                    'cost' => ($options['copy_cost'] ?? true) ? $source->cost : null,
                    'quantity_on_hand' => ($options['copy_quantity_on_hand'] ?? false)
                        ? (int) $source->quantity_on_hand
                        : 0,
                    'restock_threshold' => ($options['copy_restock_threshold'] ?? true)
                        ? $source->restock_threshold
                        : null,
                    'consumable' => ($options['copy_consumable'] ?? true) ? $source->consumable : true,
                    'notes' => ($options['copy_notes'] ?? true) ? $source->notes : null,
                    'photo_path' => $newPath,
                    'storage_location' => null,
                    'custom_field_values' => $customValues,
                ]);

                if ($options['copy_vendors'] ?? true) {
                    $sync = [];
                    foreach ($source->vendors as $vendor) {
                        /** @var Vendor $vendor */
                        if (! $this->vendorAttachableAtDestination($vendor, $destination->id)) {
                            continue;
                        }
                        $sync[$vendor->id] = [
                            'item_number' => $vendor->pivot->item_number,
                            'vendor_sku' => $vendor->pivot->vendor_sku,
                            'product_link' => $vendor->pivot->product_link,
                            'preference' => $vendor->pivot->preference,
                        ];
                    }
                    if ($sync !== []) {
                        $item->vendors()->sync($sync);
                    }
                }

                return $item;
            });
        } catch (\Throwable $e) {
            if ($newPath !== null && Storage::disk('public')->exists($newPath)) {
                Storage::disk('public')->delete($newPath);
            }
            throw $e;
        }
    }

    public function vendorAttachableAtDestination(Vendor $vendor, int $destinationLocationId): bool
    {
        if ($vendor->is_global
            && ($vendor->global_approval_status === null || $vendor->global_approval_status === 'approved')) {
            return true;
        }

        return (int) $vendor->location_id === $destinationLocationId;
    }
}
