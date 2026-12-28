<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref, computed, reactive, watch } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { formatDate, formatDateTime } from '@/Utils/dateUtils';
import { formatCurrency } from '@/Utils/currencyUtils';
import { getTransferStatusBadgeClass } from '@/Utils/statusColors';
import TransferStatusHeader from '@/Components/Locations/Transfers/TransferStatusHeader.vue';
import TransferApprovalActions from '@/Components/Locations/Transfers/TransferApprovalActions.vue';
import TransferPriceOverride from '@/Components/Locations/Transfers/TransferPriceOverride.vue';
import TransferReceiptConfig from '@/Components/Locations/Transfers/TransferReceiptConfig.vue';
import TransferDetails from '@/Components/Locations/Transfers/TransferDetails.vue';
import TransferItemsTable from '@/Components/Locations/Transfers/TransferItemsTable.vue';
import ReceiveIntoSelect from '@/Components/Locations/Transfers/ReceiveIntoSelect.vue';
import { receiptStorageChoices, resolveReceiptStorageLocation, type StorageLocationChoice } from '@/Utils/receiptStorageLocation';
import TransferJoinQrSection from '@/Components/Locations/Transfers/TransferJoinQrSection.vue';

import type {
    Location,
    SuggestedMatch,
    Transfer,
    TransferDestinationItem,
    TransferItemData,
    TransferReceiptItemFormState,
} from '@/types';

const props = defineProps<{
    location: Location;
    transfer: Transfer;
    destinationItems: TransferDestinationItem[];
    suggestedMatch: SuggestedMatch | null;
    transferItemsData?: TransferItemData[];
    trustAccountBalance: number | null;
    otherLocationName: string;
    transferValue: number;
    senderChargeSetting: 'always' | 'ask' | 'never' | null;
    canApprove: boolean;
    canSenderApprove: boolean;
    canReceiverApprove: boolean;
    canCancel: boolean;
    canComplete: boolean;
    canAcceptReturn: boolean;
    canWithdrawReturn: boolean;
    returnOfTransferId: number | null;
    pendingReturnId: number | null;
    isSource: boolean;
    isDestination: boolean;
    isGlobalAdmin: boolean;
    // Pricing confirmation props
    calculatedPrice: number;
    effectivePrice: number;
    // Return URL for back button (preserves filter state)
    returnUrl: string;
    priceDifference: number | null;
    isReceiverInitiated: boolean;
    canApprovePriceOverride: boolean;
    pricingEnabled: boolean;
}>();

const capitalizeTransferType = (type: string) => {
    return type.charAt(0).toUpperCase() + type.slice(1);
};

// Determine if a charge will be applied based on charge settings and transfer status
const willChargeBeApplied = computed(() => {
    if (!props.transfer.is_trusted_transfer) return false;
    if (!props.senderChargeSetting) return false;

    // For completed transfers, check if charge was actually applied
    if (props.transfer.status === 'completed') {
        // Explicitly check for true to avoid null/undefined issues
        return props.transfer.charge_applied === true;
    }

    // For pending transfers, predict based on charge setting
    if (props.senderChargeSetting === 'always') {
        return true;
    } else if (props.senderChargeSetting === 'never') {
        return false;
    } else if (props.senderChargeSetting === 'ask') {
        // If sender has already approved, check charge_applied
        if (props.transfer.sender_approved_at) {
            // Explicitly check for true - if false or null/undefined, no charge
            return props.transfer.charge_applied === true;
        }
        // Otherwise, charge is pending user decision
        return null; // null means "to be determined"
    }

    return false;
});

// Get the transfer impact message
const transferImpactMessage = computed(() => {
    if (willChargeBeApplied.value === null) {
        // Charge is pending sender's decision - show both possibilities
        if (props.transferValue > 0) {
            return {
                text: `${formatCurrency(0)} or ${formatCurrency(props.transferValue)} (pending sender decision)`,
                class: 'text-gray-600',
                show: true
            };
        } else {
            return {
                text: `${formatCurrency(0)} (no chargeable items)`,
                class: 'text-gray-600',
                show: true
            };
        }
    } else if (willChargeBeApplied.value === false) {
        // Show $0.00 to make it clear what the receiver will actually be charged
        return {
            text: `${formatCurrency(0)} (no charge will be applied)`,
            class: 'text-gray-600',
            show: true
        };
    } else if (props.isSource) {
        return {
            text: `+${formatCurrency(props.transferValue)} (they will owe you)`,
            class: 'text-green-fg',
            show: true
        };
    } else {
        return {
            text: `-${formatCurrency(props.transferValue)} (you will owe them)`,
            class: 'text-red-fg',
            show: true
        };
    }
});

const formatDateDisplay = (dateString: string | null) => formatDate(dateString, 'short', 'Not specified');
const formatDateTimeDisplay = (dateString: string | null) => formatDateTime(dateString, 'Not specified');

// needsReceiptConfig determines if the "Action Required: Configure Receipt Settings" section should be shown
// This should only be true when:
// 1. It's an ad-hoc transfer (not trusted)
// 2. User is at destination
// 3. Transfer is pending
// 4. Receipt hasn't been configured yet
// 5. canComplete is true (backend validates workflow constraints: sender joined, item selected, and for receiver-initiated: sender approved)
const needsReceiptConfig = computed(() =>
    !props.transfer.is_trusted_transfer &&
    props.isDestination &&
    props.transfer.status === 'pending' &&
    !props.transfer.receipt_configured_at &&
    props.canComplete
);

// For receiver-initiated ad-hoc transfers where sender has approved:
// Saving receipt settings will auto-approve and complete the transfer in one step
const willAutoCompleteOnConfig = computed(() =>
    !props.transfer.is_trusted_transfer &&
    props.isDestination &&
    props.transfer.status === 'pending' &&
    props.transfer.sender_approved_at &&
    !props.transfer.receiver_approved_at
);

// Determine if the current location is the initiator of the transfer
// For sender-initiated transfers: source location initiated (destination was null at creation)
// For receiver-initiated transfers: destination location initiated (source was null at creation)
const isInitiator = () => {
    // If source exists and destination doesn't, source is the initiator
    if (props.transfer.source_location_id && !props.transfer.destination_location_id) {
        return props.isSource;
    }
    // If destination exists and source doesn't, destination is the initiator
    if (props.transfer.destination_location_id && !props.transfer.source_location_id) {
        return props.isDestination;
    }
    // If both exist, we need to check who created it
    // The initiator is the one who requested it
    // For sender-initiated: source location requested it
    // For receiver-initiated: destination location requested it
    // We can infer this from the requested_by user's location
    // But simpler: if both locations are set, the transfer has been joined
    // In that case, we check if the current user is at the source (sender-initiated) or destination (receiver-initiated)
    // Actually, once both are set, we should hide the join link anyway (status won't be pending with null location)
    // So this case shouldn't happen, but let's default to showing to source
    return props.isSource;
};

const approveForm = useForm({
    quantity_approved: props.transfer.quantity_requested,
});

// Determine default completion option based on existing config or suggested match
const getDefaultCompletionOption = () => {
    // If receipt is already configured, use that
    if (props.transfer.completion_option) {
        return props.transfer.completion_option;
    }
    // Otherwise, use suggested match if confidence is high
    if (props.suggestedMatch && props.suggestedMatch.confidence >= 70) {
        return 'merge_suggested';
    }
    return 'create_new';
};

// Get source item for pre-filling
const getSourceItem = () => {
    return props.transfer.transfer_items?.[0]?.source_item;
};

// Pre-fill new item fields from existing config or source item
const getInitialNewItemFields = () => {
    const defaultOption = getDefaultCompletionOption();
    const sourceItem = getSourceItem();

    // If receipt is already configured with new item details, use those
    if (props.transfer.completion_option === 'create_new' && props.transfer.new_item_name) {
        return {
            new_item_name: props.transfer.new_item_name,
            new_item_sku: props.transfer.new_item_sku || '',
            new_item_price: props.transfer.new_item_price || '',
            new_item_notes: props.transfer.new_item_notes || '',
        };
    }

    // Otherwise, pre-fill from source item if "create_new" is the default option
    if (defaultOption === 'create_new' && sourceItem) {
        return {
            new_item_name: sourceItem.name,
            new_item_sku: sourceItem.sku || '',
            new_item_price: sourceItem.price?.toString() || '',
            new_item_notes: sourceItem.notes || '',
        };
    }

    return {
        new_item_name: '',
        new_item_sku: '',
        new_item_price: '',
        new_item_notes: '',
    };
};

const completeForm = useForm({
    completion_option: getDefaultCompletionOption(),
    merge_with_item_id: props.transfer.merge_with_item_id ?? (props.suggestedMatch?.id ?? null as number | null),
    destination_storage_location_id: (props.transferItemsData?.[0]?.destination_storage_location_id
        ?? props.transfer.destination_storage_location_id ?? null) as number | null,
    create_new_item: getDefaultCompletionOption() === 'create_new',
    // Fields for creating new item - pre-filled from existing config or source item
    ...getInitialNewItemFields(),
    // Multi-item support - items array will be populated on submit
    items: [] as TransferReceiptItemFormState[],
});

// Get default option for a specific transfer item
const getDefaultItemOption = (item: TransferItemData): 'merge_suggested' | 'merge_manual' | 'create_new' => {
    if (item.completion_option) {
        return item.completion_option as 'merge_suggested' | 'merge_manual' | 'create_new';
    }
    if (item.suggested_match && item.suggested_match.confidence >= 70) {
        return 'merge_suggested';
    }
    return 'create_new';
};

// Per-item form state for multi-item transfers
const itemForms = reactive<TransferReceiptItemFormState[]>(
    (props.transferItemsData ?? []).map(item => ({
        transfer_item_id: item.id,
        completion_option: getDefaultItemOption(item),
        merge_with_item_id: item.merge_with_item_id ?? item.suggested_match?.id ?? null,
        destination_storage_location_id: item.destination_storage_location_id ?? null,
        new_item_name: item.new_item_name ?? item.source_item?.name ?? '',
        new_item_sku: item.new_item_sku ?? item.source_item?.sku ?? '',
        new_item_price: item.new_item_price ?? item.source_item?.price ?? null,
        new_item_notes: item.new_item_notes ?? '',
    }))
);

// Multi-item detection computed properties
const hasMultipleItems = computed(() => (props.transferItemsData?.length ?? 0) > 1);
const itemCount = computed(() => props.transferItemsData?.length ?? (props.transfer.transfer_items?.length ?? 1));

// Check if all items are configured for multi-item transfers
const allItemsConfigured = computed(() => {
    if (!props.transferItemsData || props.transferItemsData.length === 0) {
        // Fallback to legacy single-item validation
        if (completeForm.completion_option === 'create_new') {
            return !!completeForm.new_item_name;
        }
        if (completeForm.completion_option === 'merge_suggested' || completeForm.completion_option === 'merge_manual') {
            return !!completeForm.merge_with_item_id;
        }
        return false;
    }
    return itemForms.every(item => {
        if (item.completion_option === 'create_new') {
            return !!item.new_item_name;
        }
        if (item.completion_option === 'merge_suggested' || item.completion_option === 'merge_manual') {
            return !!item.merge_with_item_id;
        }
        return false;
    });
});

// Get confidence color for match percentage
const getConfidenceColor = (confidence: number): string => {
    if (confidence >= 90) return 'bg-green-100 text-green-800';
    if (confidence >= 70) return 'bg-green-100 text-green-fg';
    if (confidence >= 50) return 'bg-yellow-100 text-yellow-800';
    return 'bg-gray-100 text-gray-700';
};

// Form for receiver approval with receipt configuration
const receiverApprovalForm = useForm({
    completion_option: getDefaultCompletionOption(),
    merge_with_item_id: props.suggestedMatch?.id ?? null as number | null,
    destination_storage_location_id: null as number | null,
    // Fields for creating new item - pre-filled if create_new is default
    ...getInitialNewItemFields(),
});

// "Receive into" choices (see receiptStorageLocation.ts)
const storageChoicesFor = (option: string, mergeWithItemId: number | null): StorageLocationChoice[] =>
    receiptStorageChoices(option, mergeWithItemId, props.destinationItems);

// Keep every receipt form's chosen location valid when its option or merge target changes.
watch(
    () => [
        `${completeForm.completion_option}:${completeForm.merge_with_item_id}`,
        `${receiverApprovalForm.completion_option}:${receiverApprovalForm.merge_with_item_id}`,
        ...itemForms.map(f => `${f.completion_option}:${f.merge_with_item_id}`),
    ].join('|'),
    () => {
        for (const receiptForm of [completeForm, receiverApprovalForm, ...itemForms]) {
            receiptForm.destination_storage_location_id = resolveReceiptStorageLocation(
                receiptForm.destination_storage_location_id, receiptForm.completion_option, receiptForm.merge_with_item_id,
                props.destinationItems,
            );
        }
    },
    { immediate: true },
);

// Track whether to show receipt configuration in receiver approval
const showReceiptConfigInApproval = ref<boolean>(false);

// Charge preference modal for sender approval
const showChargeModal = ref(false);
const isConfirmingPrice = ref(false); // Track if we're confirming price (vs simple approval)
const senderApprovalForm = useForm({
    charge_applied: false,
    confirm_calculated_price: false,
});

// Price confirmation form for sender
const showPriceConfirmation = ref(false);
const priceConfirmationForm = useForm({
    override_charge_amount: null as number | null,
});

// Computed: Should show price confirmation section
const shouldShowPriceConfirmation = computed(() => {
    // Only for trusted transfers with pricing enabled
    if (!props.transfer.is_trusted_transfer) return false;
    if (!props.pricingEnabled) return false;
    // Only for pending transfers
    if (props.transfer.status !== 'pending') return false;
    // Only for sender (source location)
    if (!props.isSource) return false;
    // Only if sender hasn't approved yet
    if (props.transfer.sender_approved_at) return false;
    // Only if both locations are paired
    if (!props.transfer.source_location_id || !props.transfer.destination_location_id) return false;
    return true;
});

// Computed: Is there a pending price override that needs receiver approval
const hasPendingPriceOverride = computed(() => {
    return props.transfer.awaiting_price_override_approval;
});

// Computed: Should show unified receiver approval + price override section
// This is true when receiver needs to approve BOTH the transfer AND a price override
const needsUnifiedReceiverApproval = computed(() => {
    return props.canReceiverApprove &&
           hasPendingPriceOverride.value &&
           props.isDestination &&
           props.canApprovePriceOverride &&
           props.transfer.status === 'pending';
});

// Combined approval: approve both transfer and price override in one action
const approveTransferAndPriceOverride = () => {
    if (confirm('Accept the transfer with the sender\'s proposed price?')) {
        // First approve the price override, which will trigger the receiver approval flow
        useForm({}).post(route('locations.transfers.approve-price-override', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

// Reject combined: reject the transfer (rejects price override which cancels transfer)
const rejectTransferAndPriceOverride = () => {
    if (confirm('Reject the sender\'s proposed price? The transfer will be cancelled.')) {
        useForm({}).post(route('locations.transfers.reject-price-override', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

// Submit price confirmation (sender confirms calculated price)
const confirmPrice = () => {
    // Check if we need to prompt for charge preference
    if (props.senderChargeSetting === 'ask') {
        // Set flag to indicate we're confirming price (not just approving)
        isConfirmingPrice.value = true;
        senderApprovalForm.confirm_calculated_price = true;
        // Show modal to ask about charging
        showChargeModal.value = true;
    } else {
        // For 'always' or 'never', proceed with approval
        useForm({
            confirm_calculated_price: true,
            charge_applied: props.senderChargeSetting === 'always',
        }).post(route('locations.transfers.sender-approve', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

// Submit price override (sender proposes different price)
const submitPriceOverride = () => {
    useForm({
        override_price: priceConfirmationForm.override_charge_amount,
        charge_applied: props.senderChargeSetting === 'always',
    }).post(route('locations.transfers.sender-approve', [props.location.id, props.transfer.id]), {
        preserveScroll: true,
    });
};

// Approve price override (receiver approves sender's proposed price)
const approvePriceOverride = () => {
    if (confirm('Accept the sender\'s proposed price?')) {
        useForm({}).post(route('locations.transfers.approve-price-override', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

// Reject price override (receiver rejects sender's proposed price)
const rejectPriceOverride = () => {
    if (confirm('Reject the sender\'s proposed price? The transfer will be cancelled.')) {
        useForm({}).post(route('locations.transfers.reject-price-override', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

const approve = () => {
    approveForm.post(route('locations.transfers.approve', [props.location.id, props.transfer.id]));
};

const senderApprove = () => {
    // Check if we need to prompt for charge preference
    // This applies to BOTH sender-initiated and receiver-initiated transfers
    // when the sender's charge_setting is 'ask'
    if (props.transfer.is_trusted_transfer && props.senderChargeSetting === 'ask') {
        // Reset flags for simple approval (not price confirmation)
        isConfirmingPrice.value = false;
        senderApprovalForm.confirm_calculated_price = false;
        // Show modal to ask about charging
        showChargeModal.value = true;
    } else {
        // For 'always' or 'never', proceed with approval
        if (confirm('Approve this transfer as the sender?')) {
            const chargeApplied = props.senderChargeSetting === 'always';
            useForm({ charge_applied: chargeApplied }).post(route('locations.transfers.sender-approve', [props.location.id, props.transfer.id]), {
                preserveScroll: true,
                onError: (errors) => {
                    console.error('Sender approval failed:', errors);
                }
            });
        }
    }
};

const handleChargeChoice = (shouldCharge: boolean) => {
    senderApprovalForm.charge_applied = shouldCharge;
    showChargeModal.value = false;
    senderApprovalForm.post(route('locations.transfers.sender-approve', [props.location.id, props.transfer.id]));
};

const receiverApprove = () => {
    // For ad-hoc transfers, show receipt configuration option
    if (!props.transfer.is_trusted_transfer) {
        showReceiptConfigInApproval.value = true;
    } else {
        // For trusted transfers, just approve without receipt config
        if (confirm('Approve this transfer as the receiver?')) {
            useForm({}).post(route('locations.transfers.receiver-approve', [props.location.id, props.transfer.id]), {
                preserveScroll: true,
                onError: (errors) => {
                    console.error('Receiver approval failed:', errors);
                }
            });
        }
    }
};

const submitReceiverApprovalWithConfig = () => {
    receiverApprovalForm.post(route('locations.transfers.receiver-approve', [props.location.id, props.transfer.id]));
};

const handleReceiverApprovalOptionChange = (option: string) => {
    receiverApprovalForm.completion_option = option;

    if (option === 'merge_suggested' && props.suggestedMatch) {
        receiverApprovalForm.merge_with_item_id = props.suggestedMatch.id;
    } else if (option === 'merge_manual') {
        receiverApprovalForm.merge_with_item_id = null;
    } else if (option === 'create_new') {
        receiverApprovalForm.merge_with_item_id = null;
        // Pre-fill new item fields from source item
        const sourceItem = props.transfer.transfer_items?.[0]?.source_item;
        if (sourceItem) {
            receiverApprovalForm.new_item_name = sourceItem.name;
            receiverApprovalForm.new_item_sku = sourceItem.sku || '';
            receiverApprovalForm.new_item_price = sourceItem.price?.toString() || '';
            receiverApprovalForm.new_item_notes = sourceItem.notes || '';
        }
    }
};

const reject = () => {
    const message = props.returnOfTransferId
        ? 'Reject this return? The other location keeps the items and nothing is refunded.'
        : 'Are you sure you want to reject this transfer?';
    if (confirm(message)) {
        useForm({}).post(route('locations.transfers.reject', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
            onError: (errors) => {
                console.error('Transfer rejection failed:', errors);
            }
        });
    }
};

const cancel = () => {
    const message = props.transfer.status === 'approved'
        ? 'Send these items back? The sender has to accept the return before the stock and any charge go back. If they reject it, you keep the items.'
        : 'Are you sure you want to cancel this transfer?';
    if (confirm(message)) {
        useForm({}).post(route('locations.transfers.cancel', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
            onError: (errors) => {
                console.error('Transfer cancellation failed:', errors);
            }
        });
    }
};

const acceptReturn = () => {
    if (confirm('Accept this return? The stock goes back into your inventory and any charge is reversed.')) {
        useForm({}).post(route('locations.transfers.accept-return', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

const withdrawReturn = () => {
    if (confirm('Withdraw this return? You keep the items, and no stock or charge moves.')) {
        useForm({}).post(route('locations.transfers.withdraw-return', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
        });
    }
};

// Handle completion option change (legacy single-item)
const handleCompletionOptionChange = (option: string) => {
    completeForm.completion_option = option;

    if (option === 'merge_suggested' && props.suggestedMatch) {
        completeForm.merge_with_item_id = props.suggestedMatch.id;
        completeForm.create_new_item = false;
    } else if (option === 'merge_manual') {
        completeForm.merge_with_item_id = null;
        completeForm.create_new_item = false;
    } else if (option === 'create_new') {
        completeForm.merge_with_item_id = null;
        completeForm.create_new_item = true;
        // Pre-fill new item fields from source item
        const sourceItem = props.transfer.transfer_items?.[0]?.source_item;
        if (sourceItem) {
            completeForm.new_item_name = sourceItem.name;
            completeForm.new_item_sku = sourceItem.sku || '';
            completeForm.new_item_price = sourceItem.price?.toString() || '';
            completeForm.new_item_notes = sourceItem.notes || '';
        }
    }
};

// Handle per-item completion option change (multi-item)
const handleItemCompletionOptionChange = (index: number, option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
    const itemForm = itemForms[index];
    const transferItem = props.transferItemsData?.[index];
    if (!itemForm || !transferItem) return;

    itemForm.completion_option = option;

    if (option === 'merge_suggested' && transferItem.suggested_match) {
        itemForm.merge_with_item_id = transferItem.suggested_match.id;
    } else if (option === 'merge_manual') {
        itemForm.merge_with_item_id = null;
    } else if (option === 'create_new') {
        itemForm.merge_with_item_id = null;
        if (transferItem.source_item) {
            itemForm.new_item_name = transferItem.source_item.name;
            itemForm.new_item_sku = transferItem.source_item.sku || '';
            itemForm.new_item_price = transferItem.source_item.price ?? null;
            itemForm.new_item_notes = '';
        }
    }
};

const complete = () => {
    console.log('Complete function called');
    // For multi-item transfers, populate the items array from itemForms
    if (props.transferItemsData && props.transferItemsData.length > 0) {
        completeForm.items = itemForms.map(item => ({ ...item }));
        console.log('Multi-item form data:', completeForm.data());
    } else {
        // Legacy single-item
        completeForm.create_new_item = completeForm.completion_option === 'create_new';
        console.log('Single-item form data:', completeForm.data());
    }
    completeForm.post(route('locations.transfers.complete', [props.location.id, props.transfer.id]), {
        onSuccess: () => {
            console.log('Transfer completed successfully');
        },
        onError: (errors) => {
            console.error('Transfer completion failed:', errors);
        },
    });
};

// Loan lines still out; the return action is hidden once all are back.
const hasUnreturnedLoanItems = computed(() =>
    (props.transfer.transfer_items ?? []).some(item => item.transfer_type === 'loan' && !item.actual_return_at)
);

const returnLoan = () => {
    if (confirm('Mark this loan as returned?')) {
        useForm({}).post(route('locations.transfers.return', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
            onError: (errors) => {
                console.error('Loan return failed:', errors);
            }
        });
    }
};

const copyJoinLink = () => {
    if (props.transfer.join_url) {
        navigator.clipboard.writeText(props.transfer.join_url);
        alert('Join link copied to clipboard!');
    }
};

const getStatusColor = (status: string) => getTransferStatusBadgeClass(status);
</script>

<template>
    <Head :title="`Transfer #${transfer.id} - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <TransferStatusHeader
                :return-url="returnUrl"
                :transfer-id="transfer.id"
                :status="transfer.status"
                :status-badge-class="getStatusColor(transfer.status)"
                :location-id="location.id"
            />
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <TransferApprovalActions
                    :transfer="transfer"
                    :location="location"
                    :can-sender-approve="canSenderApprove"
                    :should-show-price-confirmation="shouldShowPriceConfirmation"
                    :needs-unified-receiver-approval="needsUnifiedReceiverApproval"
                    :can-receiver-approve="canReceiverApprove"
                    :needs-receipt-config="needsReceiptConfig"
                    :will-auto-complete-on-config="!!willAutoCompleteOnConfig"
                    :format-date-time-display="formatDateTimeDisplay"
                    :format-currency="formatCurrency"
                    :price-difference="priceDifference"
                    :sender-approve="senderApprove"
                    :reject="reject"
                    :receiver-approve="receiverApprove"
                    :approve-transfer-and-price-override="approveTransferAndPriceOverride"
                    :reject-transfer-and-price-override="rejectTransferAndPriceOverride"
                />
                <TransferPriceOverride
                    v-model:show-price-confirmation="showPriceConfirmation"
                    :transfer="transfer"
                    :should-show-price-confirmation="shouldShowPriceConfirmation"
                    :has-pending-price-override="hasPendingPriceOverride"
                    :is-source="isSource"
                    :is-destination="isDestination"
                    :can-approve-price-override="canApprovePriceOverride"
                    :needs-unified-receiver-approval="needsUnifiedReceiverApproval"
                    :calculated-price="calculatedPrice"
                    :is-receiver-initiated="isReceiverInitiated"
                    :price-difference="priceDifference"
                    :price-confirmation-form="priceConfirmationForm"
                    :format-currency="formatCurrency"
                    :format-date-time-display="formatDateTimeDisplay"
                    :confirm-price="confirmPrice"
                    :submit-price-override="submitPriceOverride"
                    :approve-price-override="approvePriceOverride"
                    :reject-price-override="rejectPriceOverride"
                />
                <TransferReceiptConfig
                    :transfer="transfer"
                    :destination-items="destinationItems"
                    :suggested-match="suggestedMatch"
                    :transfer-items-data="transferItemsData"
                    :complete-form="completeForm"
                    :item-forms="itemForms"
                    :has-multiple-items="hasMultipleItems"
                    :item-count="itemCount"
                    :all-items-configured="allItemsConfigured"
                    :can-complete="canComplete"
                    :is-global-admin="isGlobalAdmin"
                    :is-source="isSource"
                    :is-destination="isDestination"
                    :format-currency="formatCurrency"
                    :get-confidence-color="getConfidenceColor"
                    :handle-completion-option-change="handleCompletionOptionChange"
                    :handle-item-completion-option-change="handleItemCompletionOptionChange"
                    :storage-choices-for="storageChoicesFor"
                    @complete="complete"
                />

                <!-- Transfer Details -->
                <TransferDetails
                    :transfer="transfer"
                    :format-date-time-display="formatDateTimeDisplay"
                />
                <TransferItemsTable
                    :transfer="transfer"
                    :will-charge-be-applied="willChargeBeApplied"
                    :format-date-display="formatDateDisplay"
                />

                <!-- Join Link & QR Code Section (for ad-hoc transfers, only visible to initiator) -->
                <TransferJoinQrSection
                    v-if="!transfer.is_trusted_transfer && transfer.join_token && transfer.status === 'pending' && isInitiator()"
                    :transfer="transfer"
                    @copy-link="copyJoinLink"
                />

                <!-- Approval Status (for pending transfers requiring approval, hidden when unified section is shown) -->
                <div v-if="transfer.status === 'pending' && !needsUnifiedReceiverApproval" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Approval Status</h3>

                        <!-- Initiation Info -->
                        <div class="mb-4 pb-4 border-b border-gray-200">
                            <p class="text-sm text-gray-600">
                                Initiated by <span class="font-medium text-gray-900">{{ transfer.requested_by.name }}</span> on {{ formatDateTimeDisplay(transfer.created_at) }}
                            </p>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div class="p-4 rounded-lg" :class="transfer.sender_approved_at ? 'bg-green-50 border border-green-200' : 'bg-gray-50 border border-gray-200'">
                                <div class="flex items-center gap-2">
                                    <svg v-if="transfer.sender_approved_at" class="h-5 w-5 text-green-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                    </svg>
                                    <svg v-else class="h-5 w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span class="font-medium" :class="transfer.sender_approved_at ? 'text-green-fg' : 'text-gray-600'">
                                        Sender ({{ transfer.source_location?.name || 'Awaiting pairing' }})
                                    </span>
                                </div>
                                <template v-if="transfer.sender_approved_at">
                                    <p class="text-sm text-green-fg mt-1">
                                        Approved {{ transfer.sender_approved_by ? `by ${transfer.sender_approved_by.name}` : '' }}
                                    </p>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ formatDateTimeDisplay(transfer.sender_approved_at) }}
                                    </p>
                                </template>
                                <p v-else class="text-sm text-gray-500 mt-1">Awaiting approval</p>
                            </div>
                            <div class="p-4 rounded-lg" :class="transfer.receiver_approved_at ? 'bg-green-50 border border-green-200' : 'bg-gray-50 border border-gray-200'">
                                <div class="flex items-center gap-2">
                                    <svg v-if="transfer.receiver_approved_at" class="h-5 w-5 text-green-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                    </svg>
                                    <svg v-else class="h-5 w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span class="font-medium" :class="transfer.receiver_approved_at ? 'text-green-fg' : 'text-gray-600'">
                                        Receiver ({{ transfer.destination_location?.name || 'Awaiting pairing' }})
                                    </span>
                                </div>
                                <template v-if="transfer.receiver_approved_at">
                                    <p class="text-sm text-green-fg mt-1">
                                        Approved {{ transfer.receiver_approved_by ? `by ${transfer.receiver_approved_by.name}` : '' }}
                                    </p>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ formatDateTimeDisplay(transfer.receiver_approved_at) }}
                                    </p>
                                </template>
                                <p v-else class="text-sm text-gray-500 mt-1">Awaiting approval</p>
                            </div>
                        </div>

                        <!-- Price Override Status (for trusted transfers with pricing) -->
                        <div v-if="pricingEnabled && transfer.price_overridden" class="mt-4 p-4 rounded-lg" :class="transfer.price_override_approved ? 'bg-green-50 border border-green-200' : (transfer.awaiting_price_override_approval ? 'bg-amber-50 border border-amber-200' : 'bg-gray-50 border border-gray-200')">
                            <div class="flex items-center gap-2">
                                <svg v-if="transfer.price_override_approved" class="h-5 w-5 text-green-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                <svg v-else-if="transfer.awaiting_price_override_approval" class="h-5 w-5 text-amber-fg animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <svg v-else class="h-5 w-5 text-red-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                <span class="font-medium" :class="transfer.price_override_approved ? 'text-green-fg' : (transfer.awaiting_price_override_approval ? 'text-amber-fg' : 'text-red-fg')">
                                    Price Override
                                </span>
                            </div>
                            <div class="mt-2 text-sm">
                                <p v-if="transfer.price_override_approved" class="text-green-fg">
                                    Receiver approved the proposed price of {{ formatCurrency(transfer.override_charge_amount) }}
                                </p>
                                <p v-else-if="transfer.awaiting_price_override_approval" class="text-amber-fg">
                                    Sender proposed {{ formatCurrency(transfer.override_charge_amount) }} (originally {{ formatCurrency(transfer.calculated_charge_amount) }}). Awaiting receiver approval.
                                </p>
                                <p v-else class="text-red-fg">
                                    Price override was rejected
                                </p>
                            </div>
                        </div>
                        <!-- Waiting for other party to join message -->
                        <div v-if="!transfer.is_trusted_transfer && transfer.status === 'pending' && ((isSource && !transfer.destination_location_id) || (isDestination && !transfer.source_location_id))" class="mt-4 rounded-md bg-blue-50 border border-blue-200 p-4">
                            <div class="flex">
                                <svg class="h-5 w-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="ml-3">
                                    <p class="text-sm text-blue-fg">
                                        <span v-if="isSource && !transfer.destination_location_id">
                                            Waiting for the receiver to join via the pairing link. You'll be able to approve once they join.
                                        </span>
                                        <span v-else-if="isDestination && !transfer.source_location_id">
                                            Waiting for the sender to join via the pairing link. You'll be able to approve once they join.
                                        </span>
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div v-else-if="transfer.status === 'pending' && !canSenderApprove && !canReceiverApprove && !transfer.awaiting_price_override_approval && (!transfer.sender_approved_at || !transfer.receiver_approved_at)" class="mt-4 rounded-md bg-blue-50 border border-blue-200 p-4">
                            <div class="flex">
                                <svg class="h-5 w-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="ml-3">
                                    <p class="text-sm text-blue-fg">
                                        <span v-if="!transfer.sender_approved_at && isDestination">
                                            Waiting for the sender to approve. Once they approve, you'll be able to configure how to receive the items and then approve.
                                        </span>
                                        <span v-else-if="!transfer.sender_approved_at">
                                            Waiting for the sender to approve.
                                        </span>
                                        <span v-else-if="!transfer.receiver_approved_at">
                                            Waiting for the receiver to approve.
                                        </span>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Approval buttons -->
                        <!-- Hide sender approval button if price confirmation UI is shown (sender should use that instead) -->
                        <div v-if="(canSenderApprove && !shouldShowPriceConfirmation) || canReceiverApprove" class="mt-4">
                            <!-- Simple approval for sender or trusted receiver -->
                            <div v-if="!showReceiptConfigInApproval">
                                <p class="text-sm text-gray-600 mb-2" v-if="canSenderApprove && !shouldShowPriceConfirmation">
                                    As the sender, review and approve the requested quantity.
                                </p>
                                <p class="text-sm text-gray-600 mb-2" v-else-if="canReceiverApprove && !transfer.is_trusted_transfer">
                                    As the receiver, you can approve now. You'll be prompted to configure how to receive the items.
                                </p>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <PrimaryButton v-if="canSenderApprove && !shouldShowPriceConfirmation" @click="senderApprove" type="button" class="min-h-[44px] justify-center">
                                        Approve Transfer
                                    </PrimaryButton>
                                    <template v-if="canReceiverApprove">
                                        <Link v-if="needsReceiptConfig" :href="route('locations.transfers.configure-receipt', [location.id, transfer.id])" class="w-full sm:w-auto">
                                            <PrimaryButton type="button" class="w-full min-h-[44px] justify-center">Configure receipt</PrimaryButton>
                                        </Link>
                                        <PrimaryButton v-else @click="receiverApprove" type="button" class="min-h-[44px] justify-center">
                                            Approve Transfer
                                        </PrimaryButton>
                                    </template>
                                    <DangerButton @click="reject" type="button" class="min-h-[44px] justify-center">
                                        Reject Transfer
                                    </DangerButton>
                                </div>
                            </div>

                            <!-- Receipt configuration for ad-hoc receiver approval -->
                            <div v-else class="border rounded-lg p-6 bg-gray-50">
                                <div class="mb-4">
                                    <h3 class="text-lg font-medium text-gray-900">Approve Transfer & Configure Receipt</h3>
                                    <p class="mt-1 text-sm text-gray-600">
                                        Choose how you want to receive these items. The transfer will complete automatically once both parties have approved.
                                    </p>
                                </div>

                                <div class="space-y-4">
                                    <!-- Option 1: Merge with Suggested Match (if available) -->
                                    <div v-if="suggestedMatch"
                                         class="border rounded-lg p-4 cursor-pointer transition-all bg-surface"
                                         :class="receiverApprovalForm.completion_option === 'merge_suggested'
                                             ? 'border-brand-500 bg-brand-50 ring-2 ring-brand-500'
                                             : 'border-gray-300 hover:border-brand-300'"
                                         @click="handleReceiverApprovalOptionChange('merge_suggested')">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_merge_suggested"
                                                :value="'merge_suggested'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('merge_suggested')"
                                                class="mt-1 text-link focus:ring-brand-500"
                                            />
                                            <div class="flex-1">
                                                <label for="receiver_merge_suggested" class="block font-medium text-gray-900 cursor-pointer">
                                                    Merge with Suggested Match
                                                    <span class="ml-2 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                        {{ suggestedMatch.confidence }}% match
                                                    </span>
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add quantity to existing item: <strong>{{ suggestedMatch.name }}</strong>
                                                    <span v-if="suggestedMatch.sku" class="text-gray-500">(SKU: {{ suggestedMatch.sku }})</span>
                                                </p>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 2: Merge with Manual Selection -->
                                    <div v-if="destinationItems.length > 0"
                                         class="border rounded-lg p-4 transition-all bg-surface"
                                         :class="receiverApprovalForm.completion_option === 'merge_manual'
                                             ? 'border-brand-500 bg-brand-50 ring-2 ring-brand-500'
                                             : 'border-gray-300 hover:border-brand-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_merge_manual"
                                                :value="'merge_manual'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('merge_manual')"
                                                class="mt-1 text-link focus:ring-brand-500"
                                            />
                                            <div class="flex-1">
                                                <label for="receiver_merge_manual" class="block font-medium text-gray-900 cursor-pointer" @click="handleReceiverApprovalOptionChange('merge_manual')">
                                                    Merge with Different Existing Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Choose a different item to merge with
                                                </p>

                                                <!-- Manual item selection dropdown -->
                                                <div v-if="receiverApprovalForm.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                                    <SearchableSelect
                                                        v-model="receiverApprovalForm.merge_with_item_id"
                                                        :options="destinationItems"
                                                        placeholder="Search by name, SKU, or vendor item #..."
                                                        empty-message="No items available at this location"
                                                    />
                                                    <InputError :message="receiverApprovalForm.errors.merge_with_item_id" class="mt-2" />
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 3: Create New Item -->
                                    <div class="border rounded-lg p-4 transition-all bg-surface"
                                         :class="receiverApprovalForm.completion_option === 'create_new'
                                             ? 'border-brand-500 bg-brand-50 ring-2 ring-brand-500'
                                             : 'border-gray-300 hover:border-brand-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_create_new"
                                                :value="'create_new'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('create_new')"
                                                class="mt-1 text-link focus:ring-brand-500"
                                            />
                                            <div class="flex-1">
                                                <label for="receiver_create_new" class="block font-medium text-gray-900 cursor-pointer" @click="handleReceiverApprovalOptionChange('create_new')">
                                                    Create as New Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add this as a new item in your inventory
                                                </p>

                                                <!-- New item creation fields -->
                                                <div v-if="receiverApprovalForm.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                                    <div>
                                                        <InputLabel for="receiver_new_item_name" value="Item Name *" />
                                                        <TextInput
                                                            id="receiver_new_item_name"
                                                            v-model="receiverApprovalForm.new_item_name"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                            required
                                                        />
                                                        <InputError :message="receiverApprovalForm.errors.new_item_name" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="receiver_new_item_sku" value="SKU" />
                                                        <TextInput
                                                            id="receiver_new_item_sku"
                                                            v-model="receiverApprovalForm.new_item_sku"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="receiverApprovalForm.errors.new_item_sku" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="receiver_new_item_price" value="Price" />
                                                        <TextInput
                                                            id="receiver_new_item_price"
                                                            v-model="receiverApprovalForm.new_item_price"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="receiverApprovalForm.errors.new_item_price" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="receiver_new_item_notes" value="Notes" />
                                                        <textarea
                                                            id="receiver_new_item_notes"
                                                            v-model="receiverApprovalForm.new_item_notes"
                                                            class="mt-1 block w-full rounded-md border-gray-500 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                                            rows="2"
                                                        ></textarea>
                                                        <InputError :message="receiverApprovalForm.errors.new_item_notes" class="mt-2" />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <ReceiveIntoSelect
                                        id="receiver_destination_storage_location"
                                        v-model="receiverApprovalForm.destination_storage_location_id"
                                        :choices="storageChoicesFor(receiverApprovalForm.completion_option, receiverApprovalForm.merge_with_item_id)"
                                        :error="(receiverApprovalForm.errors as Record<string, string>).destination_storage_location_id"
                                    />
                                </div>

                                <div class="flex justify-end gap-3 mt-6 pt-4 border-t">
                                    <button
                                        type="button"
                                        @click="showReceiptConfigInApproval = false"
                                        class="px-4 py-2 text-sm font-medium text-gray-700 bg-surface border border-gray-300 rounded-md hover:bg-gray-50"
                                    >
                                        Cancel
                                    </button>
                                    <PrimaryButton
                                        @click="submitReceiverApprovalWithConfig"
                                        :disabled="receiverApprovalForm.processing ||
                                            (receiverApprovalForm.completion_option === 'merge_manual' && !receiverApprovalForm.merge_with_item_id) ||
                                            (receiverApprovalForm.completion_option === 'create_new' && !receiverApprovalForm.new_item_name)"
                                        type="button"
                                    >
                                        Approve & Configure Receipt
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Trust Account Balance (only for trusted transfers) -->
                <div v-if="transfer.is_trusted_transfer" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-medium text-gray-900">Trust Account Balance</h3>
                            <!-- Price Override Applied Badge (for completed transfers with price override) -->
                            <span v-if="transfer.status === 'completed' && transfer.price_overridden && transfer.price_override_approved"
                                  class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium bg-amber-100 text-amber-800 border border-amber-200">
                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Price Override Applied
                            </span>
                        </div>
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-sm text-gray-600">Your balance with {{ otherLocationName }}</p>
                                <p class="text-2xl font-semibold" :class="trustAccountBalance !== null && trustAccountBalance >= 0 ? 'text-green-fg' : 'text-red-fg'">
                                    {{ formatCurrency(trustAccountBalance) }}
                                </p>
                                <p class="text-xs text-gray-500 mt-1">
                                    <template v-if="trustAccountBalance !== null && trustAccountBalance > 0">
                                        {{ otherLocationName }} owes you
                                    </template>
                                    <template v-else-if="trustAccountBalance !== null && trustAccountBalance < 0">
                                        You owe {{ otherLocationName }}
                                    </template>
                                    <template v-else>
                                        Accounts are balanced
                                    </template>
                                </p>
                            </div>
                            <div v-if="transferValue > 0 && transferImpactMessage.show" class="text-right text-sm">
                                <p class="font-medium text-gray-500">Transfer Impact:</p>
                                <p :class="transferImpactMessage.class">{{ transferImpactMessage.text }}</p>
                            </div>
                        </div>

                        <!-- Price Override Details (for completed transfers with approved price override) -->
                        <div v-if="transfer.status === 'completed' && transfer.price_overridden && transfer.price_override_approved"
                             class="mt-4 p-3 bg-amber-50 border border-amber-200 rounded-lg">
                            <div class="flex items-start gap-2">
                                <svg class="h-5 w-5 text-amber-fg mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="text-sm">
                                    <p class="font-medium text-amber-800">Price Override Details</p>
                                    <p class="text-amber-fg mt-1">
                                        The sender proposed a different price for this transfer, which was approved by the receiver.
                                    </p>
                                    <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-amber-800">
                                        <span>
                                            <span class="text-amber-fg">Original:</span>
                                            <span class="line-through">{{ formatCurrency(transfer.calculated_charge_amount) }}</span>
                                        </span>
                                        <span>
                                            <span class="text-amber-fg">Final:</span>
                                            <span class="font-semibold">{{ formatCurrency(transfer.override_charge_amount) }}</span>
                                        </span>
                                        <span v-if="priceDifference !== null">
                                            <span class="text-amber-fg">Difference:</span>
                                            <span :class="priceDifference > 0 ? 'text-red-fg' : 'text-green-fg'">
                                                {{ priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                                            </span>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Pending Actions (Source can approve/reject, or global admin from either side) -->
                <div v-if="canApprove" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            Approve Transfer
                            <span v-if="isGlobalAdmin && !isSource" class="text-sm font-normal text-link">(Admin Override)</span>
                        </h3>
                        <form @submit.prevent="approve" class="space-y-4">
                            <div>
                                <InputLabel for="quantity_approved" value="Quantity to Approve" />
                                <TextInput
                                    id="quantity_approved"
                                    v-model="approveForm.quantity_approved"
                                    type="number"
                                    min="1"
                                    :max="transfer.quantity_requested"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="approveForm.errors.quantity_approved" class="mt-2" />
                            </div>
                            <div class="flex flex-col sm:flex-row gap-3">
                                <PrimaryButton :disabled="approveForm.processing" class="min-h-[44px] justify-center">Approve</PrimaryButton>
                                <DangerButton @click="reject" type="button" class="min-h-[44px] justify-center">Reject</DangerButton>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Pending - Requester can cancel their own request -->
                <div v-if="canCancel && transfer.status === 'pending'" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Cancel Request</h3>
                        <p class="text-sm text-gray-600 mb-4">You can cancel this transfer request if it's no longer needed.</p>
                        <SecondaryButton @click="cancel" class="min-h-[44px]">Cancel Request</SecondaryButton>
                    </div>
                </div>
                <!-- Destination can send an approved transfer back (a return the sender accepts or rejects) -->
                <div v-if="canCancel && transfer.status === 'approved'" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">No longer need these items?</h3>
                        <p class="text-sm text-gray-600 mb-4">Cancelling sends a return to {{ transfer.source_location?.name ?? 'the sender' }}. If they accept it, the stock and any charge go back. If they reject it, you keep the items and complete this transfer as usual.</p>
                        <SecondaryButton @click="cancel" class="min-h-[44px]">Cancel and Send Back</SecondaryButton>
                    </div>
                </div>

                <!-- Approved transfer with a return waiting for the sender -->
                <div v-if="pendingReturnId" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-2">Return requested</h3>
                        <p class="text-sm text-gray-600">
                            This transfer was cancelled and is waiting for {{ transfer.source_location?.name ?? 'the sender' }} to accept the return
                            (<Link :href="route('locations.transfers.show', [location.id, pendingReturnId])" class="text-indigo-600 hover:underline">Transfer #{{ pendingReturnId }}</Link>).
                            If they reject it, or the return is withdrawn, this transfer can be completed as usual.
                        </p>
                    </div>
                </div>

                <!-- Return transfer: where it came from, and accept/reject for the original sender -->
                <div v-if="returnOfTransferId" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-2">Return of Transfer #{{ returnOfTransferId }}</h3>
                        <p class="text-sm text-gray-600 mb-4">
                            {{ transfer.source_location?.name ?? 'The receiver' }} cancelled
                            <Link :href="route('locations.transfers.show', [location.id, returnOfTransferId])" class="text-indigo-600 hover:underline">Transfer #{{ returnOfTransferId }}</Link>
                            after it was approved
                            <template v-if="transfer.status === 'cancelled'">and asked to send the items back, then withdrew the return and kept the items.</template>
                            <template v-else>and asked to send the items back.</template>
                            <template v-if="canAcceptReturn">Accepting puts the stock back where it came from and reverses any charge. Rejecting leaves the items with them and refunds nothing.</template>
                            <template v-else-if="canWithdrawReturn">If you need the items after all, withdraw the return and complete the original transfer as usual. No stock or charge moves.</template>
                        </p>
                        <SecondaryButton v-if="canWithdrawReturn" @click="withdrawReturn" type="button" class="min-h-[44px]">Withdraw Return</SecondaryButton>
                        <div v-if="canAcceptReturn" class="flex flex-col sm:flex-row gap-3">
                            <PrimaryButton @click="acceptReturn" type="button" class="min-h-[44px] justify-center">Accept Return</PrimaryButton>
                            <DangerButton @click="reject" type="button" class="min-h-[44px] justify-center">Reject Return</DangerButton>
                        </div>
                    </div>
                </div>

                <!-- Loan Return Actions (Source can mark as returned) -->
                <div v-if="transfer.status === 'completed' && transfer.effective_transfer_type === 'loan' && transfer.source_location_id === location.id && hasUnreturnedLoanItems" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Loan Return</h3>
                        <p class="text-sm text-gray-600 mb-4">Mark this loan as returned when items are received back.</p>
                        <PrimaryButton @click="returnLoan" type="button" class="min-h-[44px]">Mark as Returned</PrimaryButton>
                    </div>
                </div>
            </div>
        </div>

        <!-- Charge Preference Modal for Sender Approval -->
        <!-- Shows for both sender-initiated and receiver-initiated transfers when charge_setting is 'ask' -->
        <Modal :show="showChargeModal" @close="showChargeModal = false" max-width="md">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Charge for Transfer?
                </h2>
                <p class="text-sm text-gray-600 mb-6">
                    Would you like to charge <strong>{{ props.otherLocationName }}</strong> for this transfer?
                    <span v-if="props.transferValue > 0">
                        This will add the transfer value ({{ formatCurrency(props.transferValue) }}) to your trust relationship balance.
                    </span>
                </p>
                <div class="flex flex-col sm:flex-row justify-end gap-3">
                    <SecondaryButton @click="handleChargeChoice(false)" class="min-h-[44px] justify-center">
                        Don't Charge
                    </SecondaryButton>
                    <PrimaryButton @click="handleChargeChoice(true)" class="min-h-[44px] justify-center">
                        Charge for Transfer
                    </PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

