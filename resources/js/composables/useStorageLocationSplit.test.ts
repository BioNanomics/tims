import { describe, expect, it } from 'vitest';
import { nextTick, reactive, ref } from 'vue';
import type { StorageLocationNode } from '@/Components/StorageLocationInput.vue';
import { useStorageLocationSplit, type StorageLocationSplitForm } from './useStorageLocationSplit';

// Inventory Cage > White Toolbox > B3, plus a robot and a separate shelf.
const tree: StorageLocationNode[] = [
    {
        id: 1, name: 'Inventory Cage', path: 'Inventory Cage', depth: 0, children: [
            {
                id: 2, name: 'White Toolbox', path: 'Inventory Cage > White Toolbox', depth: 1, children: [
                    { id: 3, name: 'B3', path: 'Inventory Cage > White Toolbox > B3', depth: 2 },
                ],
            },
        ],
    },
    { id: 4, name: 'Robot', path: 'Robot', depth: 0, type: 'robot' },
    { id: 5, name: 'Slatwall', path: 'Slatwall', depth: 0 },
];

function makeForm(overrides: Partial<StorageLocationSplitForm>): StorageLocationSplitForm {
    return reactive({
        quantity_on_hand: 8,
        storage_location_ids: [],
        quantity_split_by_location: false,
        storage_location_quantities: {},
        ...overrides,
    }) as StorageLocationSplitForm;
}

describe('useStorageLocationSplit', () => {
    it('keeps the stock of an unsplit item that loads tagged at a bin and its parents (#320)', () => {
        const form = makeForm({
            storage_location_ids: [1, 2, 3],
            storage_location_quantities: { 1: 0, 2: 0, 3: 0 },
        });

        const { seededLocationPath } = useStorageLocationSplit(form, ref(tree));

        expect(form.quantity_on_hand).toBe(8);
        expect(form.quantity_split_by_location).toBe(true);
        expect(form.storage_location_quantities).toEqual({ 1: 0, 2: 0, 3: 8 });
        expect(seededLocationPath.value).toBe('Inventory Cage > White Toolbox > B3');
    });

    it('recomputes an already-split item from its per-location quantities', () => {
        const form = makeForm({
            quantity_on_hand: 99,
            quantity_split_by_location: true,
            storage_location_ids: [3, 5],
            storage_location_quantities: { 3: 2, 5: 3 },
        });

        const { seededLocationPath } = useStorageLocationSplit(form, ref(tree));

        expect(form.quantity_on_hand).toBe(5);
        expect(seededLocationPath.value).toBeNull();
    });

    it('leaves an unsplit single-location item alone', () => {
        const form = makeForm({ storage_location_ids: [3], storage_location_quantities: { 3: 0 } });

        const { isSplitByLocation } = useStorageLocationSplit(form, ref(tree));

        expect(form.quantity_on_hand).toBe(8);
        expect(form.quantity_split_by_location).toBe(false);
        expect(isSplitByLocation.value).toBe(false);
    });

    it('seeds into a non-robot location when a robot is tagged', async () => {
        const form = makeForm({ storage_location_ids: [5], storage_location_quantities: { 5: 0 } });
        useStorageLocationSplit(form, ref(tree));

        form.storage_location_ids = [4, 5];
        await nextTick();

        expect(form.storage_location_quantities[5]).toBe(8);
        expect(form.quantity_on_hand).toBe(8);
    });

    it('clears the notice when the extra locations are unticked', async () => {
        const form = makeForm({ storage_location_ids: [1, 2, 3], storage_location_quantities: { 1: 0, 2: 0, 3: 0 } });
        const { seededLocationPath } = useStorageLocationSplit(form, ref(tree));

        form.storage_location_ids = [3];
        await nextTick();

        expect(seededLocationPath.value).toBeNull();
        expect(form.quantity_split_by_location).toBe(false);
    });
});
