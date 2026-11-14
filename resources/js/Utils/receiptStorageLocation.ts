/**
 * "Receive into" choices for incoming transfer stock. Shared by the Configure Receipt
 * page and the receipt / receiver-approval panels on the transfer page.
 *
 * Only offered when merging into an item tracked per storage location. New items and
 * items with a single total arrive without choosing a location.
 */

export interface StorageLocationChoice {
    id: number;
    path: string;
    type: 'bin' | 'robot';
    quantity?: number;
}

export interface ReceivableItem {
    id: number;
    storage_location_choices?: StorageLocationChoice[];
    default_storage_location_id?: number | null;
}

export type CompletionOption = 'merge_suggested' | 'merge_manual' | 'create_new' | string;

/**
 * Where stock can go: the merge target's own storage locations when it's tracked per
 * location. Fewer than two means no choice (new item, an item with a single total, or an
 * item in only one location): the dropdown is hidden and the server decides.
 */
export function receiptStorageChoices(
    option: CompletionOption,
    mergeWithItemId: number | null,
    destinationItems: ReceivableItem[],
): StorageLocationChoice[] {
    if (option === 'create_new') {
        return [];
    }
    const target = destinationItems.find(item => item.id === mergeWithItemId);
    return target?.storage_location_choices ?? [];
}

/**
 * Keep a chosen location valid when the option or merge target changes: keep it if it's
 * still a choice, otherwise default to the target's fullest spare location, or none when
 * there's no choice to make.
 */
export function resolveReceiptStorageLocation(
    current: number | null,
    option: CompletionOption,
    mergeWithItemId: number | null,
    destinationItems: ReceivableItem[],
): number | null {
    const choices = receiptStorageChoices(option, mergeWithItemId, destinationItems);
    if (choices.length < 2) {
        return null;
    }
    if (choices.some(choice => choice.id === current)) {
        return current;
    }
    const target = destinationItems.find(item => item.id === mergeWithItemId);
    return target?.default_storage_location_id ?? choices[0]?.id ?? null;
}
