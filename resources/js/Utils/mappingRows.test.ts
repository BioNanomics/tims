import { describe, it, expect } from 'vitest';
import { changedMappingRows, syncMappingRows, type MappingRow } from './mappingRows';

const row = (category_id: number, finance_category_id: number | null = null): MappingRow => ({ category_id, finance_category_id });
const finance = [100, 200];

describe('syncMappingRows', () => {
    it('keeps an unsaved choice on its own category when one is added above it', () => {
        const rows = syncMappingRows([row(1), row(2, 100)], [row(1), row(2)], [row(3), row(1), row(2)], finance);
        expect(rows).toEqual([row(3), row(1), row(2, 100)]);
    });

    it('drops the row of a deleted category', () => {
        const rows = syncMappingRows([row(1, 100), row(2, 200)], [row(1), row(2)], [row(2)], finance);
        expect(rows).toEqual([row(2, 200)]);
    });

    it('follows a new order', () => {
        const rows = syncMappingRows([row(1, 100), row(2)], [row(1), row(2)], [row(2), row(1)], finance);
        expect(rows).toEqual([row(2), row(1, 100)]);
    });

    it('takes a newer saved value for a row that was not edited', () => {
        const rows = syncMappingRows([row(1, 100), row(2)], [row(1, 100), row(2)], [row(1, 200), row(2, 100)], finance);
        expect(rows).toEqual([row(1, 200), row(2, 100)]);
    });

    it('keeps a choice that was cleared but not saved', () => {
        const rows = syncMappingRows([row(1, null)], [row(1, 100)], [row(1, 100)], finance);
        expect(rows).toEqual([row(1, null)]);
    });

    it('forgets an unsaved choice whose finance category was removed', () => {
        const rows = syncMappingRows([row(1, 100), row(2, 200)], [row(1), row(2)], [row(1), row(2)], [200]);
        expect(rows).toEqual([row(1), row(2, 200)]);
    });
});

describe('changedMappingRows', () => {
    it('returns only the rows that were edited, including a cleared one', () => {
        const rows = changedMappingRows([row(1, 100), row(2, 200), row(3, null)], [row(1, 100), row(2), row(3, 100)]);
        expect(rows).toEqual([row(2, 200), row(3, null)]);
    });

    it('returns nothing when nothing was edited', () => {
        expect(changedMappingRows([row(1, 100), row(2)], [row(1, 100), row(2)])).toEqual([]);
    });
});
