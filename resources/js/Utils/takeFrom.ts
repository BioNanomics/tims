/**
 * "Take from" for outgoing transfer lines whose item is tracked per storage location.
 * With fewer than two locations there's no choice to make, and the server decides.
 */
import type { StorageLocationChoice } from '@/Utils/receiptStorageLocation';

interface TakeFromLine {
    item_id: number;
    quantity: number;
    source_storage_location_id?: number | null;
}

/** Keep the chosen location if the item still has it, otherwise the one with the most available. */
export function resolveTakeFrom(choices: StorageLocationChoice[], current?: number | null): number | null {
    if (choices.length < 2) {
        return null;
    }

    return choices.find(choice => choice.id === current)?.id ?? choices[0].id;
}

/** Why the quantity can't come from the chosen location, counting what's already on the transfer. */
export function takeFromError(
    choices: StorageLocationChoice[],
    storageLocationId: number | null,
    itemId: number,
    quantity: number,
    lines: TakeFromLine[],
): string | undefined {
    const choice = choices.length > 1 ? choices.find(c => c.id === storageLocationId) : undefined;
    if (!choice) {
        return undefined;
    }
    const alreadyAdded = lines
        .filter(line => line.item_id === itemId && line.source_storage_location_id === choice.id)
        .reduce((sum, line) => sum + line.quantity, 0);
    const available = Math.max(0, (choice.quantity ?? 0) - alreadyAdded);

    return quantity > available
        ? `Only ${available} available at ${choice.path}. Add the rest from another location.`
        : undefined;
}
