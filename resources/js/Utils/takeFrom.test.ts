import { describe, expect, it } from 'vitest';
import { resolveTakeFrom, takeFromError } from './takeFrom';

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
