import { describe, it, expect } from 'vitest';
import { packOrder, describePackOrder, describeCartLine, hasPackedLines } from './packUtils';

describe('packOrder', () => {
    it('rounds part-packs up and reports the extra units', () => {
        expect(packOrder(30, 25)).toEqual({ unitsNeeded: 30, packSize: 25, packs: 2, unitsOrdered: 50, extraUnits: 20 });
    });

    it('has no extra when the need is a whole number of packs', () => {
        expect(packOrder(50, 25)).toMatchObject({ packs: 2, unitsOrdered: 50, extraUnits: 0 });
    });

    it('treats a missing or invalid pack size as sold individually', () => {
        expect(packOrder(7, null)).toMatchObject({ packSize: 1, packs: 7, unitsOrdered: 7, extraUnits: 0 });
        expect(packOrder(7, 0)).toMatchObject({ packSize: 1, packs: 7 });
    });

    it('orders nothing when nothing is needed', () => {
        expect(packOrder(0, 25)).toMatchObject({ packs: 0, unitsOrdered: 0, extraUnits: 0 });
    });
});

describe('describePackOrder', () => {
    it('describes packs, total units and extra', () => {
        expect(describePackOrder(packOrder(30, 25))).toBe('2 packs of 25 = 50 (+20 extra)');
    });

    it('uses the singular for one pack and leaves out extra when there is none', () => {
        expect(describePackOrder(packOrder(100, 100))).toBe('1 pack of 100 = 100');
    });

    it('shows nothing for items sold individually', () => {
        expect(describePackOrder(packOrder(30, 1))).toBeNull();
    });
});

describe('describeCartLine', () => {
    it('shows packs, the units they cover and the units needed', () => {
        expect(describeCartLine({ quantity: 2, pack_size: 25, units_needed: 30, units_ordered: 50 }))
            .toBe('2 × 25-pack (50 units; 30 needed)');
    });

    it('shows a plain quantity for items sold individually', () => {
        expect(describeCartLine({ quantity: 3, pack_size: 1, units_needed: 3, units_ordered: 3 })).toBe('qty 3');
    });
});

describe('hasPackedLines', () => {
    it('is true only when some line is ordered in packs', () => {
        const single = { quantity: 3, pack_size: 1, units_needed: 3, units_ordered: 3 };
        const packed = { quantity: 2, pack_size: 25, units_needed: 30, units_ordered: 50 };

        expect(hasPackedLines([single])).toBe(false);
        expect(hasPackedLines([single, packed])).toBe(true);
        expect(hasPackedLines([])).toBe(false);
    });
});
