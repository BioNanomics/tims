/**
 * "Take from" for outgoing transfer lines whose item is tracked per storage location.
 * With fewer than two locations there's no choice to make, and the server decides.
 */
import type { TransferSourceStorageLine } from '@/types';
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

/** Take one line from several locations, with an amount for each, instead of from one. */
export const SPLIT = 'split';

/** What the approving sender picked for a line: a location, null for automatic, or amounts per location. */
export interface TakeFromChoice {
    from: number | null | typeof SPLIT;
    amounts: Record<number, number | ''>;
}

/** Amounts to start a split with: as much as possible from the chosen location, the rest from the next ones. */
export function startSplit(line: TransferSourceStorageLine, from: number | null): Record<number, number> {
    const amounts: Record<number, number> = {};
    let remaining = line.quantity;
    const chosenFirst = [...line.choices].sort((a, b) => Number(b.id === from) - Number(a.id === from));
    for (const choice of chosenFirst) {
        amounts[choice.id] = Math.min(remaining, Math.max(0, choice.quantity ?? 0));
        remaining -= amounts[choice.id];
    }

    return amounts;
}

/** Why a split can't be used yet, or undefined when it adds up. */
export function splitError(line: TransferSourceStorageLine, amounts: TakeFromChoice['amounts']): string | undefined {
    const tooMany = line.choices.find(choice => Number(amounts[choice.id] || 0) > Math.max(0, choice.quantity ?? 0));
    if (tooMany) {
        return `Only ${Math.max(0, tooMany.quantity ?? 0)} available at ${tooMany.path}.`;
    }
    const total = line.choices.reduce((sum, choice) => sum + Number(amounts[choice.id] || 0), 0);

    return total === line.quantity ? undefined : `These add up to ${total}, but ${line.quantity} were requested.`;
}

/** The fields to send when approving as the sender. */
export function takeFromPayload(choices: Record<number, TakeFromChoice>) {
    const source_storage_location_ids: Record<number, number | null> = {};
    const source_splits: Record<number, Record<number, number>> = {};
    for (const [lineId, choice] of Object.entries(choices)) {
        if (choice.from === SPLIT) {
            source_splits[Number(lineId)] = Object.fromEntries(
                Object.entries(choice.amounts).map(([id, amount]) => [id, Number(amount || 0)]),
            );
        } else {
            source_storage_location_ids[Number(lineId)] = choice.from;
        }
    }

    return { source_storage_location_ids, source_splits };
}
