import { describe, expect, it } from 'vitest';
import { resolveTakeFrom, SPLIT, splitError, startSplit, takeFromError, takeFromPayload } from './takeFrom';

const choices = [
    { id: 1, path: 'Drawer', type: 'bin' as const, quantity: 600 },
    { id: 2, path: 'Organizer', type: 'bin' as const, quantity: 72 },
];

describe('resolveTakeFrom', () => {
    it('defaults to the location with the most available', () => {
        expect(resolveTakeFrom(choices)).toBe(1);
        expect(resolveTakeFrom(choices, 99)).toBe(1);
    });

    it('keeps a chosen location the item still has', () => {
        expect(resolveTakeFrom(choices, 2)).toBe(2);
    });

    it('chooses nothing when there is no choice to make', () => {
        expect(resolveTakeFrom([], 2)).toBeNull();
        expect(resolveTakeFrom([choices[0]], 1)).toBeNull();
    });
});

describe('takeFromError', () => {
    it('allows what the location has and refuses more', () => {
        expect(takeFromError(choices, 2, 5, 72, [])).toBeUndefined();
        expect(takeFromError(choices, 2, 5, 73, [])).toContain('Only 72 available at Organizer');
    });

    it('counts lines already taking this item from that location', () => {
        const lines = [
            { item_id: 5, quantity: 70, source_storage_location_id: 2 },
            { item_id: 5, quantity: 500, source_storage_location_id: 1 },
            { item_id: 6, quantity: 50, source_storage_location_id: 2 },
        ];
        expect(takeFromError(choices, 2, 5, 2, lines)).toBeUndefined();
        expect(takeFromError(choices, 2, 5, 3, lines)).toContain('Only 2 available');
    });

    it('has nothing to check without a choice', () => {
        expect(takeFromError([], null, 5, 1000, [])).toBeUndefined();
        expect(takeFromError(choices, null, 5, 1000, [])).toBeUndefined();
    });
});

describe('splitting a line', () => {
    const line = { id: 9, item_name: 'Rivet', quantity: 75, can_split: true, source_storage_location_id: 1, choices };

    it('starts with the chosen location and fills up from the others', () => {
        expect(startSplit(line, 2)).toEqual({ 2: 72, 1: 3 });
        expect(startSplit(line, 1)).toEqual({ 1: 75, 2: 0 });
        expect(startSplit(line, null)).toEqual({ 1: 75, 2: 0 });
    });

    it('has to add up and stay within what each location has', () => {
        expect(splitError(line, { 1: 50, 2: 25 })).toBeUndefined();
        expect(splitError(line, { 1: 50, 2: '' })).toBe('These add up to 50, but 75 were requested.');
        expect(splitError(line, { 1: 2, 2: 73 })).toBe('Only 72 available at Organizer.');
    });

    it('sends either a location or amounts for each line', () => {
        expect(takeFromPayload({
            7: { from: 2, amounts: {} },
            8: { from: null, amounts: {} },
            9: { from: SPLIT, amounts: { 1: 50, 2: 25, 3: '' } },
        })).toEqual({
            source_storage_location_ids: { 7: 2, 8: null },
            source_splits: { 9: { 1: 50, 2: 25, 3: 0 } },
        });
    });
});
