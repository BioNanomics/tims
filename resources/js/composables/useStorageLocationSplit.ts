import { computed, ref, watch, type Ref } from 'vue';
import type { StorageLocationNode } from '@/Components/StorageLocationInput.vue';

export type StorageLocationSplitForm = {
    quantity_on_hand: string | number;
    storage_location_ids: number[];
    quantity_split_by_location: boolean;
    storage_location_quantities: Record<number, number>;
};

/**
 * Keeps an item form's quantity_split_by_location and total quantity_on_hand (the sum of
 * every location, robots included) in sync with its tagged storage locations and their
 * per-location quantities.
 *
 * An item is split whenever it is tagged at 2+ locations or at a robot (stock on a robot is
 * on hand but not available, so it must be tracked separately).
 */
export function useStorageLocationSplit(form: StorageLocationSplitForm, storageLocations: Ref<StorageLocationNode[]>) {
    // Storage location id -> node and parent id.
    const nodes = computed(() => {
        const byId = new Map<number, { node: StorageLocationNode; parentId: number | null }>();
        const walk = (list: StorageLocationNode[], parentId: number | null) => {
            for (const node of list) {
                byId.set(node.id, { node, parentId });
                if (node.children && node.children.length > 0) walk(node.children, node.id);
            }
        };
        walk(storageLocations.value, null);
        return byId;
    });

    const isLocationRobot = (locationId: number) => nodes.value.get(locationId)?.node.type === 'robot';

    const isAncestorOfAny = (locationId: number, ids: number[]) =>
        ids.some(id => {
            let parentId = nodes.value.get(id)?.parentId ?? null;
            while (parentId !== null) {
                if (parentId === locationId) return true;
                parentId = nodes.value.get(parentId)?.parentId ?? null;
            }
            return false;
        });

    const isSplitByLocation = computed(() =>
        form.storage_location_ids.length >= 2 || form.storage_location_ids.some(isLocationRobot)
    );

    // Set when the form had to place the item's existing stock into one location because it
    // is tagged at several locations but its stock isn't split yet (e.g. a bin plus its parent
    // locations, from when picking a bin also ticked its parents). Shown as a notice.
    const seededLocationPath = ref<string | null>(null);

    // Starts from the item's saved split state, not "unknown": an item that is saved as
    // unsplit but loads with 2+ tagged locations is about to become split, and its
    // per-location quantities are all 0. Without the seed below, the first run would replace
    // its real quantity on hand with that 0 sum (issue #320).
    let wasSplit = form.quantity_split_by_location;

    // Runs immediately (not just on change) so that opening Edit on an already-split item
    // recomputes the authoritative on-hand figure from its per-location quantities right away.
    watch(
        () => [form.storage_location_ids, form.storage_location_quantities] as const,
        ([ids, quantities]) => {
            const split = ids.length >= 2 || ids.some(isLocationRobot);
            form.quantity_split_by_location = split;

            // When an unsplit item starts being split (a second location or a robot is tagged,
            // or it was loaded already tagged at several), its per-location quantities are all
            // still 0. Seed the stock it already has into one location first, so the computed
            // total doesn't wipe it to 0. Prefer a non-robot location that isn't a parent of
            // another tagged location, then any non-robot one.
            if (split && !wasSplit) {
                const current = Number(form.quantity_on_hand) || 0;
                const allZero = ids.every(id => !(Number(quantities[id]) || 0));
                if (current > 0 && allZero && ids.length > 0) {
                    const spare = ids.filter(id => !isLocationRobot(id));
                    const seedId = spare.find(id => !isAncestorOfAny(id, ids)) ?? spare[0] ?? ids[0];
                    quantities[seedId] = current;
                    seededLocationPath.value = nodes.value.get(seedId)?.node.path ?? null;
                }
            }
            if (!split) {
                seededLocationPath.value = null;
            }
            wasSplit = split;

            if (split) {
                form.quantity_on_hand = ids.reduce((total, id) => total + (Number(quantities[id]) || 0), 0);
            }
        },
        { deep: true, immediate: true },
    );

    return { isSplitByLocation, seededLocationPath };
}
