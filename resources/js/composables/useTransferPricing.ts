import { computed, ref, type Ref } from 'vue';
import type { ChargeSetting, TrustedLocation } from '@/types';

type TransferFormSlice = {
    use_pairing_code: boolean;
    direction: 'incoming' | 'outgoing';
    other_location_id: string;
};

/**
 * Charge-setting UI state and derived flags for the transfer create flow.
 */
export function useTransferPricing(
    form: TransferFormSlice,
    trustedPartnersForTransfer: Ref<TrustedLocation[]>,
    selectedItemsTotal: Ref<number>,
    /** Truthy when the add-row has a valid pending line (Vue may infer a broad computed type). */
    hasValidPendingItem: Ref<unknown>,
    selectedItems: Ref<unknown[]>,
) {
    const showChargeModal = ref(false);
    const showPriceConfirmModal = ref(false);
    const priceOverrideEnabled = ref(false);
    const priceOverrideValue = ref('');

    const selectedTrustedLocation = computed(() => {
        if (!form.other_location_id) return null;
        return trustedPartnersForTransfer.value?.find(
            loc => loc.id === Number(form.other_location_id),
        ) ?? null;
    });

    const senderChargeSetting = computed((): ChargeSetting | null => {
        if (form.use_pairing_code) return null;

        if (form.direction === 'outgoing') {
            return selectedTrustedLocation.value?.current_location_charge_setting ?? null;
        }
        return selectedTrustedLocation.value?.charge_setting ?? null;
    });

    const shouldPromptForCharge = computed(() => {
        return (
            !form.use_pairing_code &&
            form.direction === 'outgoing' &&
            senderChargeSetting.value === 'ask'
        );
    });

    const shouldShowPriceConfirmation = computed(() => {
        return (
            !form.use_pairing_code &&
            form.direction === 'outgoing' &&
            senderChargeSetting.value === 'always' &&
            selectedItemsTotal.value > 0
        );
    });

    const shouldShowRunningTotal = computed(() => {
        return (
            !form.use_pairing_code &&
            !!senderChargeSetting.value &&
            (selectedItems.value.length > 0 || !!hasValidPendingItem.value) &&
            selectedItemsTotal.value > 0
        );
    });

    const resetPriceConfirmUi = () => {
        priceOverrideEnabled.value = false;
        priceOverrideValue.value = '';
    };

    return {
        showChargeModal,
        showPriceConfirmModal,
        priceOverrideEnabled,
        priceOverrideValue,
        selectedTrustedLocation,
        senderChargeSetting,
        shouldPromptForCharge,
        shouldShowPriceConfirmation,
        shouldShowRunningTotal,
        resetPriceConfirmUi,
    };
}
