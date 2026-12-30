import { resolveTakeFrom } from '@/Utils/takeFrom';
import { computed, type ComputedRef, type Ref } from 'vue';
import type { TransferCreateItem, TransferDraftData, TransferSelectedLine } from '@/types';

const DRAFT_MAX_AGE_MS = 24 * 60 * 60 * 1000;

export function useTransferDraftStorage(
    draftStorageKey: ComputedRef<string | null>,
) {
    const hasDraft = computed(() => {
        if (!draftStorageKey.value) return false;
        try {
            return localStorage.getItem(draftStorageKey.value) !== null;
        } catch {
            return false;
        }
    });

    const save = (data: TransferDraftData) => {
        if (!draftStorageKey.value) return;
        try {
            localStorage.setItem(draftStorageKey.value, JSON.stringify(data));
        } catch (e) {
            console.error('Failed to save draft:', e);
        }
    };

    const load = (): TransferDraftData | null => {
        if (!draftStorageKey.value) return null;
        try {
            const draftJson = localStorage.getItem(draftStorageKey.value);
            if (!draftJson) return null;
            const draft = JSON.parse(draftJson) as TransferDraftData;
            const age = Date.now() - draft.timestamp;
            if (age > DRAFT_MAX_AGE_MS) {
                clear();
                return null;
            }
            return draft;
        } catch (e) {
            console.error('Failed to load draft:', e);
            return null;
        }
    };

    const clear = () => {
        if (!draftStorageKey.value) return;
        try {
            localStorage.removeItem(draftStorageKey.value);
        } catch (e) {
            console.error('Failed to clear draft:', e);
        }
    };

    return { hasDraft, save, load, clear };
}

/**
 * Reconcile saved draft line items against currently available inventory.
 */
export function validateTransferDraftLines(
    draftItems: TransferDraftData['selectedItems'],
    availableItems: TransferCreateItem[],
): {
    validatedItems: TransferSelectedLine[];
    removedItems: string[];
    adjustedItems: string[];
} {
    const validatedItems: TransferSelectedLine[] = [];
    const removedItems: string[] = [];
    const adjustedItems: string[] = [];

    for (const draftItem of draftItems) {
        const item = availableItems.find(i => i.id === draftItem.item_id);

        if (!item) {
            removedItems.push(`Item ID ${draftItem.item_id}`);
            continue;
        }

        const availableQty = item.available_quantity ?? item.quantity_on_hand;

        if (availableQty <= 0) {
            removedItems.push(item.name);
            continue;
        }

        let finalQuantity = draftItem.quantity;
        if (draftItem.quantity > availableQty) {
            finalQuantity = availableQty;
            adjustedItems.push(`${item.name}: reduced from ${draftItem.quantity} to ${availableQty}`);
        }

        validatedItems.push({
            item_id: item.id,
            quantity: finalQuantity,
            item,
            transfer_type: draftItem.transfer_type,
            expected_return_at: draftItem.expected_return_at,
            source_storage_location_id: resolveTakeFrom(item.source_storage_location_choices ?? [], draftItem.source_storage_location_id),
        });
    }

    return { validatedItems, removedItems, adjustedItems };
}

export function buildTransferDraftPayload(options: {
    selectedLocationId: Ref<number | null>;
    form: {
        direction: 'incoming' | 'outgoing';
        use_pairing_code: boolean;
        other_location_id: string;
        notes: string;
        charge_applied: boolean;
    };
    selectedItems: Ref<TransferSelectedLine[]>;
    currentItemId: Ref<number | string | null>;
    currentQuantity: Ref<number>;
    currentTransferType: Ref<'permanent' | 'loan'>;
    currentExpectedReturnAt: Ref<string>;
    currentTakeFromId: Ref<number | null>;
}): TransferDraftData {
    const {
        selectedLocationId,
        form,
        selectedItems,
        currentItemId,
        currentQuantity,
        currentTransferType,
        currentExpectedReturnAt,
        currentTakeFromId,
    } = options;

    return {
        timestamp: Date.now(),
        selected_location_id: selectedLocationId.value,
        direction: form.direction,
        use_pairing_code: form.use_pairing_code,
        other_location_id: form.other_location_id ? Number(form.other_location_id) : null,
        selectedItems: selectedItems.value.map(item => ({
            item_id: item.item_id,
            quantity: item.quantity,
            transfer_type: item.transfer_type,
            expected_return_at: item.expected_return_at,
            source_storage_location_id: item.source_storage_location_id,
        })),
        notes: form.notes,
        charge_applied: form.charge_applied,
        pending_item: currentItemId.value
            ? {
                  item_id: currentItemId.value,
                  quantity: currentQuantity.value,
                  transfer_type: currentTransferType.value,
                  expected_return_at: currentExpectedReturnAt.value,
                  source_storage_location_id: currentTakeFromId.value,
              }
            : null,
    };
}
