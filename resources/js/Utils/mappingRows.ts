export interface MappingRow {
    category_id: number;
    finance_category_id: number | null;
}

/**
 * Brings the mapping form in line with the item categories the server just sent.
 *
 * Rows follow `latest`: added categories appear, deleted ones go, and the order matches.
 * A choice that differs from `saved` (what the form last knew as saved) is an unsaved edit and is
 * kept, unless its finance category is gone. Every other row takes the latest saved value.
 */
export function syncMappingRows(
    current: MappingRow[],
    saved: MappingRow[],
    latest: MappingRow[],
    financeCategoryIds: number[],
): MappingRow[] {
    const choices = (rows: MappingRow[]) => new Map(rows.map((r) => [r.category_id, r.finance_category_id]));
    const currentChoices = choices(current);
    const savedChoices = choices(saved);

    return latest.map((row) => {
        const choice = currentChoices.get(row.category_id);
        const edited = choice !== undefined && choice !== savedChoices.get(row.category_id);
        const available = choice === null || financeCategoryIds.includes(choice as number);

        return { ...row, finance_category_id: edited && available ? choice : row.finance_category_id };
    });
}
