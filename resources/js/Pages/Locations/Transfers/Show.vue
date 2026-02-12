<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref, computed, reactive } from 'vue';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import QrcodeVue from 'qrcode.vue';

interface Location {
    id: number;
    name: string;
}

interface User {
    id: number;
    name: string;
}

interface TransferItem {
    id: number;
    quantity: number;
    source_item: {
        id: number;
        name: string;
        sku: string | null;
        price: number | null;
        notes?: string | null;
    } | null;
    destination_item: {
        id: number;
        name: string;
        sku: string | null;
    } | null;
    source_item_name: string | null;
    destination_item_name: string | null;
    merged: boolean;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string | null;
}

interface Transfer {
    id: number;
    source_location_id: number | null;
    destination_location_id: number | null;
    effective_transfer_type: string;
    status: string;
    quantity_requested: number;
    quantity_approved: number | null;
    notes: string | null;
    source_location: Location | null;
    destination_location: Location | null;
    requested_by: User;
    approved_by: User | null;
    created_at: string;
    // Dual approval fields
    is_trusted_transfer: boolean;
    join_token: string | null;
    join_token_expires_at: string | null;
    join_url: string | null;
    sender_approved_at: string | null;
    sender_approved_by: User | null;
    receiver_approved_at: string | null;
    receiver_approved_by: User | null;
    completed_at: string | null;
    // Charge fields
    charge_applied: boolean;
    charge_amount: number | null;
    // Price override fields
    calculated_charge_amount: number | null;
    override_charge_amount: number | null;
    price_overridden: boolean;
    price_overridden_at: string | null;
    price_override_approved: boolean | null;
    price_override_approved_at: string | null;
    awaiting_price_override_approval: boolean;
    // Receipt configuration fields
    completion_option: string | null;
    merge_with_item_id: number | null;
    new_item_name: string | null;
    new_item_sku: string | null;
    new_item_price: string | null;
    new_item_notes: string | null;
    receipt_configured_at: string | null;
    // Transfer items
    transfer_items: TransferItem[];
}

interface Item {
    id: number;
    name: string;
    sku: string;
    quantity_on_hand: number;
    price?: number | null;
    vendor_item_numbers?: string[];
}

interface SuggestedMatch extends Item {
    confidence: number;
}

interface TransferItemData {
    id: number;
    source_item: {
        id: number;
        name: string;
        sku: string | null;
        price: number | null;
        quantity_on_hand: number;
        notes?: string | null;
    } | null;
    quantity: number;
    quantity_approved: number | null;
    completion_option: string | null;
    merge_with_item_id: number | null;
    new_item_name: string | null;
    new_item_sku: string | null;
    new_item_price: number | null;
    new_item_notes: string | null;
    receipt_configured_at: string | null;
    suggested_match: SuggestedMatch | null;
}

const props = defineProps<{
    location: Location;
    transfer: Transfer;
    destinationItems: Item[];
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

const formatCurrency = (amount: number | null) => {
    if (amount === null) return 'N/A';
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(amount);
};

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
            class: 'text-green-600',
            show: true
        };
    } else {
        return {
            text: `-${formatCurrency(props.transferValue)} (you will owe them)`,
            class: 'text-red-600',
            show: true
        };
    }
});

const formatDate = (dateString: string | null) => {
    if (!dateString) return 'Not specified';
    const date = new Date(dateString);
    return new Intl.DateTimeFormat('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric'
    }).format(date);
};

const formatDateTime = (dateString: string | null) => {
    if (!dateString) return 'Not specified';
    const date = new Date(dateString);
    return new Intl.DateTimeFormat('en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true
    }).format(date);
};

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
    create_new_item: getDefaultCompletionOption() === 'create_new',
    // Fields for creating new item - pre-filled from existing config or source item
    ...getInitialNewItemFields(),
    // Multi-item support - items array will be populated on submit
    items: [] as ItemFormState[],
});

// Per-item form state interface for multi-item transfers
interface ItemFormState {
    transfer_item_id: number;
    completion_option: 'merge_suggested' | 'merge_manual' | 'create_new';
    merge_with_item_id: number | null;
    new_item_name: string;
    new_item_sku: string;
    new_item_price: number | null;
    new_item_notes: string;
}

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
const itemForms = reactive<ItemFormState[]>(
    (props.transferItemsData ?? []).map(item => ({
        transfer_item_id: item.id,
        completion_option: getDefaultItemOption(item),
        merge_with_item_id: item.merge_with_item_id ?? item.suggested_match?.id ?? null,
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
    if (confidence >= 70) return 'bg-green-100 text-green-700';
    if (confidence >= 50) return 'bg-yellow-100 text-yellow-800';
    return 'bg-gray-100 text-gray-700';
};

// Form for receiver approval with receipt configuration
const receiverApprovalForm = useForm({
    completion_option: getDefaultCompletionOption(),
    merge_with_item_id: props.suggestedMatch?.id ?? null as number | null,
    // Fields for creating new item - pre-filled if create_new is default
    ...getInitialNewItemFields(),
});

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
    if (confirm('Are you sure you want to reject this transfer?')) {
        useForm({}).post(route('locations.transfers.reject', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
            onError: (errors) => {
                console.error('Transfer rejection failed:', errors);
            }
        });
    }
};

const cancel = () => {
    if (confirm('Are you sure you want to cancel this transfer?')) {
        useForm({}).post(route('locations.transfers.cancel', [props.location.id, props.transfer.id]), {
            preserveScroll: true,
            onError: (errors) => {
                console.error('Transfer cancellation failed:', errors);
            }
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

const isJoinTokenExpired = () => {
    if (!props.transfer.join_token_expires_at) return true;
    return new Date(props.transfer.join_token_expires_at) < new Date();
};

const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-blue-100 text-blue-800',
        completed: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        cancelled: 'bg-gray-100 text-gray-800',
        returned: 'bg-purple-100 text-purple-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
};
</script>

<template>
    <Head :title="`Transfer #${transfer.id} - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <BackButton :href="returnUrl" aria-label="Back to transfers" />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Transfer #{{ transfer.id }}</h2>
                    <span :class="['px-3 py-1 rounded-full text-sm font-medium', getStatusColor(transfer.status)]">
                        {{ transfer.status.toUpperCase() }}
                    </span>
                </div>
                <!-- Export PDF Button - Only visible for completed transfers -->
                <a
                    v-if="transfer.status === 'completed'"
                    :href="route('locations.transfers.export-pdf', [location.id, transfer.id])"
                    class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:opacity-25 transition ease-in-out duration-150"
                    target="_blank"
                >
                    <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    Export PDF
                </a>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- ============================================================ -->
                <!-- PENDING ACTIONS SECTION - All actionable items at the top    -->
                <!-- ============================================================ -->

                <!-- Sender Approval Action (when canSenderApprove and not showing price confirmation) -->
                <div v-if="canSenderApprove && !shouldShowPriceConfirmation && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-emerald-500 to-emerald-600 shadow-xl sm:rounded-xl border-2 border-emerald-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve as Sender</h3>
                                <p class="text-lg text-emerald-100 leading-relaxed mb-4">
                                    {{ transfer.destination_location?.name || 'The receiver' }} is requesting items from your inventory.
                                    Review and approve this transfer to proceed.
                                </p>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <button
                                        @click="senderApprove"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-white border border-transparent rounded-lg font-bold text-emerald-600 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        Approve Transfer
                                    </button>
                                    <button
                                        @click="reject"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        Reject Transfer
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- UNIFIED: Receiver Approval + Price Override (when both needed) -->
                <div v-if="needsUnifiedReceiverApproval" class="overflow-hidden bg-gradient-to-r from-violet-500 to-purple-600 shadow-xl sm:rounded-xl border-2 border-violet-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve Transfer & Price</h3>
                                <p class="text-lg text-violet-100 leading-relaxed mb-4">
                                    {{ transfer.source_location?.name || 'The sender' }} is transferring items to your inventory and has proposed a custom price.
                                    Review the details below and approve both the transfer and pricing in one step.
                                </p>

                                <!-- Approval Status Summary -->
                                <div class="bg-white/10 rounded-lg p-4 mb-4">
                                    <h4 class="text-white font-medium mb-3">Transfer Status</h4>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <!-- Sender Status -->
                                        <div class="flex items-center gap-2">
                                            <svg v-if="transfer.sender_approved_at" class="h-5 w-5 text-green-300 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                            </svg>
                                            <svg v-else class="h-5 w-5 text-violet-300 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <div>
                                                <p class="text-white text-sm font-medium">
                                                    Sender: {{ transfer.source_location?.name || 'Awaiting pairing' }}
                                                </p>
                                                <p class="text-violet-200 text-xs">
                                                    <template v-if="transfer.sender_approved_at">
                                                        Approved{{ transfer.sender_approved_by ? ` by ${transfer.sender_approved_by.name}` : '' }}
                                                        <br>
                                                        <span class="text-violet-300">{{ formatDateTime(transfer.sender_approved_at) }}</span>
                                                    </template>
                                                    <template v-else>Awaiting approval</template>
                                                </p>
                                            </div>
                                        </div>
                                        <!-- Receiver Status (You) -->
                                        <div class="flex items-center gap-2">
                                            <svg class="h-5 w-5 text-amber-300 flex-shrink-0 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <div>
                                                <p class="text-white text-sm font-medium">
                                                    Receiver: {{ transfer.destination_location?.name }} <span class="text-amber-300">(You)</span>
                                                </p>
                                                <p class="text-amber-200 text-xs">Your approval needed</p>
                                            </div>
                                        </div>
                                    </div>
                                    <!-- Initiated By -->
                                    <div class="mt-3 pt-3 border-t border-white/20">
                                        <p class="text-violet-200 text-xs">
                                            Initiated by {{ transfer.requested_by?.name || 'Unknown' }} on {{ formatDateTime(transfer.created_at) }}
                                        </p>
                                    </div>
                                </div>

                                <!-- Price Comparison -->
                                <div class="bg-white/10 rounded-lg p-4 mb-4">
                                    <h4 class="text-white font-medium mb-3">Price Details</h4>
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                        <div>
                                            <p class="text-violet-200 text-sm">Original Calculated Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-violet-200 text-sm">Sender's Proposed Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-violet-200 text-sm">Difference</p>
                                            <p :class="[
                                                'text-xl font-bold',
                                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                                            ]">
                                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Unified Action Buttons -->
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <button
                                        @click="approveTransferAndPriceOverride"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-white border border-transparent rounded-lg font-bold text-violet-600 hover:bg-violet-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        Accept Transfer & Price
                                    </button>
                                    <button
                                        @click="rejectTransferAndPriceOverride"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        Reject Transfer
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Receiver Approval Action (when canReceiverApprove and not needsReceiptConfig and NO price override pending - trusted transfers) -->
                <div v-if="canReceiverApprove && !needsReceiptConfig && !needsUnifiedReceiverApproval && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-emerald-500 to-emerald-600 shadow-xl sm:rounded-xl border-2 border-emerald-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Approve as Receiver</h3>
                                <p class="text-lg text-emerald-100 leading-relaxed mb-4">
                                    {{ transfer.source_location?.name || 'The sender' }} is transferring items to your inventory.
                                    Review and approve this transfer to proceed.
                                </p>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <button
                                        @click="receiverApprove"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-white border border-transparent rounded-lg font-bold text-emerald-600 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        Approve Transfer
                                    </button>
                                    <button
                                        @click="reject"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        Reject Transfer
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Receipt configuration CTA for ad-hoc destination -->
                <div v-if="needsReceiptConfig" class="overflow-hidden bg-gradient-to-r from-indigo-500 to-indigo-600 shadow-xl sm:rounded-xl border-2 border-indigo-400">
                    <div class="p-8">
                        <div class="flex items-start justify-between gap-6">
                            <div class="flex-1">
                                <div class="flex items-center gap-3 mb-3">
                                    <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20">
                                        <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                                        </svg>
                                    </div>
                                    <h3 class="text-2xl font-bold text-white">
                                        {{ willAutoCompleteOnConfig ? 'Final Step: Configure & Complete Transfer' : 'Action Required: Configure Receipt Settings' }}
                                    </h3>
                                </div>
                                <p class="text-lg text-indigo-100 leading-relaxed">
                                    <template v-if="willAutoCompleteOnConfig">
                                        The sender has approved this transfer. Configure how to receive these items and the transfer will complete automatically. Choose whether to merge with an existing item or create a new one.
                                    </template>
                                    <template v-else>
                                        Before you can approve this transfer, you need to decide how to receive these items. Choose whether to merge with an existing item in your inventory or create a new one.
                                    </template>
                                </p>
                                <div class="mt-4 flex items-center gap-2 text-indigo-100">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span class="text-sm">
                                        {{ willAutoCompleteOnConfig ? 'Saving will approve and complete the transfer' : 'This only takes a minute and can be changed later' }}
                                    </span>
                                </div>
                            </div>
                            <div class="flex flex-col gap-3">
                                <Link :href="route('locations.transfers.configure-receipt', [location.id, transfer.id])">
                                    <button class="inline-flex items-center px-8 py-4 bg-white border border-transparent rounded-lg font-bold text-indigo-600 hover:bg-indigo-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg hover:shadow-xl transform hover:scale-105">
                                        <svg class="h-6 w-6 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                        </svg>
                                        {{ willAutoCompleteOnConfig ? 'Configure & Complete' : 'Configure Now' }}
                                    </button>
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Price Confirmation Section (for sender on trusted transfers with pricing enabled) -->
                <div v-if="shouldShowPriceConfirmation" class="overflow-hidden bg-gradient-to-r from-amber-500 to-amber-600 shadow-xl sm:rounded-xl border-2 border-amber-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Confirm Transfer Price</h3>
                                <p class="text-lg text-amber-100 leading-relaxed mb-4">
                                    <template v-if="isReceiverInitiated">
                                        {{ transfer.destination_location?.name }} has requested items from your inventory.
                                    </template>
                                    <template v-else>
                                        You are transferring items to {{ transfer.destination_location?.name }}.
                                    </template>
                                    Please review and confirm the pricing before approving.
                                </p>

                                <!-- Price Summary -->
                                <div class="bg-white/10 rounded-lg p-4 mb-4">
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <p class="text-amber-200 text-sm">Calculated Price (based on your item prices)</p>
                                            <p class="text-white text-2xl font-bold">{{ formatCurrency(calculatedPrice) }}</p>
                                        </div>
                                        <div v-if="transfer.price_overridden">
                                            <p class="text-amber-200 text-sm">Your Proposed Price</p>
                                            <p class="text-white text-2xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                                            <p v-if="transfer.awaiting_price_override_approval" class="text-amber-200 text-xs mt-1">
                                                Awaiting receiver approval
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Price Confirmation Options -->
                                <div v-if="!transfer.price_overridden" class="space-y-4">
                                    <div class="flex flex-col sm:flex-row gap-3">
                                        <button
                                            @click="confirmPrice"
                                            :disabled="priceConfirmationForm.processing"
                                            class="inline-flex items-center justify-center px-6 py-3 bg-white border border-transparent rounded-lg font-bold text-amber-600 hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg disabled:opacity-50"
                                        >
                                            <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                            </svg>
                                            Confirm Price & Approve
                                        </button>
                                        <button
                                            @click="showPriceConfirmation = !showPriceConfirmation"
                                            class="inline-flex items-center justify-center px-6 py-3 bg-white/20 border border-white/30 rounded-lg font-medium text-white hover:bg-white/30 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all"
                                        >
                                            <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                            </svg>
                                            Propose Different Price
                                        </button>
                                    </div>

                                    <!-- Price Override Form -->
                                    <div v-if="showPriceConfirmation" class="bg-white/10 rounded-lg p-4 mt-4">
                                        <h4 class="text-white font-medium mb-3">Propose a Different Price</h4>
                                        <p class="text-amber-100 text-sm mb-3">
                                            If you believe the calculated price is incorrect, you can propose a different amount.
                                            <template v-if="isReceiverInitiated">
                                                The receiver will need to approve your proposed price.
                                            </template>
                                        </p>
                                        <div class="flex flex-col sm:flex-row gap-3">
                                            <div class="flex-1">
                                                <InputLabel for="override_price" value="Proposed Price" class="text-white" />
                                                <TextInput
                                                    id="override_price"
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    v-model="priceConfirmationForm.override_charge_amount"
                                                    class="mt-1 block w-full"
                                                    placeholder="Enter proposed price"
                                                />
                                                <InputError :message="priceConfirmationForm.errors.override_charge_amount" class="mt-2" />
                                            </div>
                                            <div class="flex items-end">
                                                <button
                                                    @click="submitPriceOverride"
                                                    :disabled="priceConfirmationForm.processing || !priceConfirmationForm.override_charge_amount"
                                                    class="inline-flex items-center justify-center px-6 py-2 bg-white border border-transparent rounded-lg font-bold text-amber-600 hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg disabled:opacity-50"
                                                >
                                                    Submit Proposal
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Waiting for approval message -->
                                <div v-else-if="transfer.awaiting_price_override_approval" class="bg-white/10 rounded-lg p-4">
                                    <div class="flex items-center gap-3">
                                        <svg class="h-5 w-5 text-amber-200 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <p class="text-white">
                                            Waiting for {{ transfer.destination_location?.name }} to approve your proposed price of {{ formatCurrency(transfer.override_charge_amount) }}.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Waiting for Price Override Approval Section (for sender after proposing different price) -->
                <div v-if="hasPendingPriceOverride && isSource && transfer.status === 'pending'" class="overflow-hidden bg-gradient-to-r from-amber-500 to-amber-600 shadow-xl sm:rounded-xl border-2 border-amber-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Awaiting Price Approval</h3>
                                <p class="text-lg text-amber-100 leading-relaxed mb-4">
                                    You have proposed a different price for this transfer. Waiting for {{ transfer.destination_location?.name }} to review and approve your proposal.
                                </p>

                                <!-- Price Summary -->
                                <div class="bg-white/10 rounded-lg p-4">
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                        <div>
                                            <p class="text-amber-200 text-sm">Original Calculated Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-amber-200 text-sm">Your Proposed Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-amber-200 text-sm">Difference</p>
                                            <p :class="[
                                                'text-xl font-bold',
                                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                                            ]">
                                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Price Override Approval Section (for receiver when sender proposed different price, but NOT when unified approval is shown) -->
                <div v-if="hasPendingPriceOverride && isDestination && canApprovePriceOverride && !needsUnifiedReceiverApproval" class="overflow-hidden bg-gradient-to-r from-blue-500 to-blue-600 shadow-xl sm:rounded-xl border-2 border-blue-400">
                    <div class="p-8">
                        <div class="flex items-start gap-6">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-white/20 flex-shrink-0">
                                <svg class="h-7 w-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h3 class="text-2xl font-bold text-white mb-2">Action Required: Review Price Proposal</h3>
                                <p class="text-lg text-blue-100 leading-relaxed mb-4">
                                    {{ transfer.source_location?.name }} has proposed a different price for this transfer. Please review and decide whether to accept or reject.
                                </p>

                                <!-- Price Comparison -->
                                <div class="bg-white/10 rounded-lg p-4 mb-4">
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                        <div>
                                            <p class="text-blue-200 text-sm">Original Calculated Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.calculated_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-blue-200 text-sm">Sender's Proposed Price</p>
                                            <p class="text-white text-xl font-bold">{{ formatCurrency(transfer.override_charge_amount) }}</p>
                                        </div>
                                        <div>
                                            <p class="text-blue-200 text-sm">Difference</p>
                                            <p :class="[
                                                'text-xl font-bold',
                                                priceDifference && priceDifference > 0 ? 'text-red-300' : 'text-green-300'
                                            ]">
                                                {{ priceDifference && priceDifference > 0 ? '+' : '' }}{{ formatCurrency(priceDifference) }}
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Approval Buttons -->
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <button
                                        @click="approvePriceOverride"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-white border border-transparent rounded-lg font-bold text-blue-600 hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-white transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        Accept Proposed Price
                                    </button>
                                    <button
                                        @click="rejectPriceOverride"
                                        class="inline-flex items-center justify-center px-6 py-3 bg-red-500 border border-transparent rounded-lg font-bold text-white hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 transition-all shadow-lg"
                                    >
                                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        Reject & Cancel Transfer
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Approved Actions (Destination can complete/receive items) -->
                <!-- Also shown for pending transfers where receiver has approved (to configure merge settings) -->
                <!-- Only show if canComplete AND (user is at destination OR is global admin at destination) -->
                <div v-if="canComplete && (isDestination || (isGlobalAdmin && !isSource))" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            {{ transfer.status === 'approved' ? 'Receive Items' : 'Configure Receipt Settings' }}
                            <span v-if="isGlobalAdmin && !isDestination" class="text-sm font-normal text-indigo-600">(Admin Override)</span>
                        </h3>

                        <!-- Show indicator if receipt settings are already configured -->
                        <div v-if="transfer.receipt_configured_at && transfer.status === 'pending'" class="mb-4 rounded-md bg-blue-50 border border-blue-200 p-3">
                            <div class="flex items-start">
                                <svg class="h-5 w-5 text-blue-400 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="ml-3">
                                    <p class="text-sm text-blue-800">
                                        Receipt settings already configured. You can update them below if needed.
                                    </p>
                                </div>
                            </div>
                        </div>

                        <p class="text-sm text-gray-600 mb-6">
                            <template v-if="transfer.status === 'approved'">
                                Receive {{ transfer.quantity_approved }} units of
                                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                                from {{ transfer.source_location?.name || 'source location' }}.
                            </template>
                            <template v-else-if="transfer.receiver_approved_at">
                                Configure how you want to receive {{ transfer.quantity_requested }} units of
                                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                                from {{ transfer.source_location?.name || 'source location' }}.
                                The transfer will be completed automatically when the sender approves.
                            </template>
                            <template v-else>
                                Configure how you want to receive {{ transfer.quantity_requested }} units of
                                <span class="font-semibold">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                                from {{ transfer.source_location?.name || 'source location' }}.
                                You can approve the transfer after configuring these settings.
                            </template>
                        </p>

                        <form @submit.prevent="complete" class="space-y-6">
                            <!-- Multi-item header -->
                            <div v-if="hasMultipleItems" class="bg-indigo-50 border border-indigo-200 rounded-lg p-4 mb-4">
                                <div class="flex items-center gap-2">
                                    <svg class="h-5 w-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                    </svg>
                                    <span class="font-medium text-indigo-900">Multi-Item Transfer</span>
                                    <span class="text-sm text-indigo-700">({{ itemCount }} items)</span>
                                </div>
                                <p class="mt-1 text-sm text-indigo-700">Configure how you want to receive each item below.</p>
                            </div>

                            <!-- Single-item Source Details (legacy) -->
                            <div v-if="!hasMultipleItems" class="bg-gray-50 p-4 rounded-md border border-gray-200">
                                <h4 class="text-sm font-medium text-gray-700 mb-2">Source Item Details</h4>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500">Name:</span>
                                        <span class="ml-2 font-medium">{{ transfer.transfer_items?.[0]?.source_item?.name }}</span>
                                    </div>
                                    <div>
                                        <span class="text-gray-500">SKU:</span>
                                        <span class="ml-2 font-medium">{{ transfer.transfer_items?.[0]?.source_item?.sku || 'N/A' }}</span>
                                    </div>
                                    <div>
                                        <span class="text-gray-500">Price:</span>
                                        <span class="ml-2 font-medium">{{ formatCurrency(transfer.transfer_items?.[0]?.source_item?.price ?? null) }}</span>
                                    </div>
                                    <div>
                                        <span class="text-gray-500">Quantity:</span>
                                        <span class="ml-2 font-medium">{{ transfer.quantity_approved }}</span>
                                    </div>
                                </div>
                            </div>

                            <!-- Multi-item Configuration -->
                            <div v-if="hasMultipleItems" class="space-y-6">
                                <div v-for="(itemForm, index) in itemForms" :key="itemForm.transfer_item_id" class="space-y-4">
                                    <!-- Item Header -->
                                    <div class="flex items-center gap-3 pb-2" :class="{ 'border-t pt-6': index > 0 }">
                                        <div class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-100 text-indigo-700 font-semibold text-sm">
                                            {{ index + 1 }}
                                        </div>
                                        <div class="flex-1">
                                            <h4 class="text-lg font-semibold text-gray-900">
                                                {{ transferItemsData?.[index]?.source_item?.name ?? 'Unknown Item' }}
                                            </h4>
                                            <p class="text-sm text-gray-500">
                                                Quantity: {{ transferItemsData?.[index]?.quantity ?? 0 }}
                                                <span v-if="transferItemsData?.[index]?.source_item?.sku"> · SKU: {{ transferItemsData[index].source_item?.sku }}</span>
                                                <span v-if="transferItemsData?.[index]?.source_item?.price"> · {{ formatCurrency(transferItemsData[index].source_item?.price ?? null) }}</span>
                                            </p>
                                        </div>
                                        <span v-if="transferItemsData?.[index]?.receipt_configured_at" class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                            Configured
                                        </span>
                                    </div>

                                    <!-- Receipt Options for this item -->
                                    <div class="space-y-3 pl-11">
                                        <!-- Option 1: Merge with Suggested Match (if available) -->
                                        <div v-if="transferItemsData?.[index]?.suggested_match"
                                             class="border rounded-lg p-4 cursor-pointer transition-all"
                                             :class="itemForm.completion_option === 'merge_suggested'
                                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                                 : 'border-gray-300 hover:border-indigo-300'"
                                             @click="handleItemCompletionOptionChange(index, 'merge_suggested')">
                                            <div class="flex items-start gap-3">
                                                <input type="radio" :id="`merge_suggested_${index}`" value="merge_suggested"
                                                       v-model="itemForm.completion_option"
                                                       @change="handleItemCompletionOptionChange(index, 'merge_suggested')"
                                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                                <div class="flex-1">
                                                    <div class="flex items-center gap-2">
                                                        <label :for="`merge_suggested_${index}`" class="font-medium text-gray-900 cursor-pointer">
                                                            Merge with Suggested Match
                                                        </label>
                                                        <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold', getConfidenceColor(transferItemsData[index].suggested_match?.confidence ?? 0)]">
                                                            {{ transferItemsData[index].suggested_match?.confidence ?? 0 }}% match
                                                        </span>
                                                    </div>
                                                    <p class="mt-1 text-sm text-gray-600">
                                                        {{ transferItemsData[index].suggested_match?.name }}
                                                        <span v-if="transferItemsData[index].suggested_match?.sku" class="text-gray-500">({{ transferItemsData[index].suggested_match?.sku }})</span>
                                                    </p>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Option 2: Manual Merge -->
                                        <div v-if="destinationItems.length > 0"
                                             class="border rounded-lg p-4 transition-all"
                                             :class="itemForm.completion_option === 'merge_manual'
                                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                                 : 'border-gray-300 hover:border-indigo-300'">
                                            <div class="flex items-start gap-3">
                                                <input type="radio" :id="`merge_manual_${index}`" value="merge_manual"
                                                       v-model="itemForm.completion_option"
                                                       @change="handleItemCompletionOptionChange(index, 'merge_manual')"
                                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                                <div class="flex-1">
                                                    <label :for="`merge_manual_${index}`" class="font-medium text-gray-900 cursor-pointer"
                                                           @click="handleItemCompletionOptionChange(index, 'merge_manual')">
                                                        Merge with Different Existing Item
                                                    </label>
                                                    <div v-if="itemForm.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                                        <SearchableSelect
                                                            v-model="itemForm.merge_with_item_id"
                                                            :options="destinationItems"
                                                            placeholder="Search by name, SKU, or vendor item #..."
                                                            empty-message="No items available at this location"
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Option 3: Create New Item -->
                                        <div class="border rounded-lg p-4 transition-all"
                                             :class="itemForm.completion_option === 'create_new'
                                                 ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                                 : 'border-gray-300 hover:border-indigo-300'">
                                            <div class="flex items-start gap-3">
                                                <input type="radio" :id="`create_new_${index}`" value="create_new"
                                                       v-model="itemForm.completion_option"
                                                       @change="handleItemCompletionOptionChange(index, 'create_new')"
                                                       class="mt-1 text-indigo-600 focus:ring-indigo-500" />
                                                <div class="flex-1">
                                                    <label :for="`create_new_${index}`" class="font-medium text-gray-900 cursor-pointer"
                                                           @click="handleItemCompletionOptionChange(index, 'create_new')">
                                                        Create as New Item
                                                    </label>
                                                    <div v-if="itemForm.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                                        <div>
                                                            <InputLabel :for="`new_item_name_${index}`" value="Item Name *" />
                                                            <TextInput :id="`new_item_name_${index}`" v-model="itemForm.new_item_name"
                                                                        type="text" class="mt-1 block w-full" required />
                                                        </div>
                                                        <div class="grid grid-cols-2 gap-3">
                                                            <div>
                                                                <InputLabel :for="`new_item_sku_${index}`" value="SKU" />
                                                                <TextInput :id="`new_item_sku_${index}`" v-model="itemForm.new_item_sku"
                                                                            type="text" class="mt-1 block w-full" />
                                                            </div>
                                                            <div>
                                                                <InputLabel :for="`new_item_price_${index}`" value="Price" />
                                                                <TextInput :id="`new_item_price_${index}`" v-model="itemForm.new_item_price"
                                                                            type="number" step="0.01" class="mt-1 block w-full" />
                                                            </div>
                                                        </div>
                                                        <div>
                                                            <InputLabel :for="`new_item_notes_${index}`" value="Notes" />
                                                            <textarea :id="`new_item_notes_${index}`" v-model="itemForm.new_item_notes"
                                                                      rows="2" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Single-item Completion Options (legacy) -->
                            <div v-if="!hasMultipleItems" class="space-y-4">
                                <h4 class="text-sm font-medium text-gray-900">How would you like to receive these items?</h4>

                                <!-- Option 1: Merge with Suggested Match (if available) -->
                                <div v-if="suggestedMatch"
                                     class="border rounded-lg p-4 cursor-pointer transition-all"
                                     :class="completeForm.completion_option === 'merge_suggested'
                                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                         : 'border-gray-300 hover:border-indigo-300'"
                                     @click="handleCompletionOptionChange('merge_suggested')">
                                    <div class="flex items-start gap-3">
                                        <input
                                            type="radio"
                                            id="merge_suggested"
                                            :value="'merge_suggested'"
                                            v-model="completeForm.completion_option"
                                            @change="handleCompletionOptionChange('merge_suggested')"
                                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <div class="flex-1">
                                            <label for="merge_suggested" class="block font-medium text-gray-900 cursor-pointer">
                                                Merge with Suggested Match
                                                <span class="ml-2 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                    {{ suggestedMatch.confidence }}% match
                                                </span>
                                            </label>
                                            <div class="mt-2 text-sm text-gray-600 space-y-1">
                                                <div><span class="font-medium">Item:</span> {{ suggestedMatch.name }}</div>
                                                <div><span class="font-medium">SKU:</span> {{ suggestedMatch.sku || 'N/A' }}</div>
                                                <div><span class="font-medium">Current Quantity:</span> {{ suggestedMatch.quantity_on_hand }}</div>
                                                <div><span class="font-medium">Price:</span> {{ formatCurrency(suggestedMatch.price ?? null) }}</div>
                                                <div class="text-xs text-gray-500 mt-2">
                                                    The transferred quantity will be added to this existing item.
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Option 2: Merge with Manual Selection -->
                                <div v-if="destinationItems.length > 0"
                                     class="border rounded-lg p-4 transition-all"
                                     :class="completeForm.completion_option === 'merge_manual'
                                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                         : 'border-gray-300 hover:border-indigo-300'">
                                    <div class="flex items-start gap-3">
                                        <input
                                            type="radio"
                                            id="merge_manual"
                                            :value="'merge_manual'"
                                            v-model="completeForm.completion_option"
                                            @change="handleCompletionOptionChange('merge_manual')"
                                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <div class="flex-1">
                                            <label for="merge_manual" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('merge_manual')">
                                                Merge with Different Existing Item
                                            </label>
                                            <p class="mt-1 text-sm text-gray-600">
                                                Choose a different item from your inventory to merge with.
                                            </p>

                                            <!-- Manual item selection dropdown -->
                                            <div v-if="completeForm.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                                <SearchableSelect
                                                    v-model="completeForm.merge_with_item_id"
                                                    :options="destinationItems"
                                                    placeholder="Search by name, SKU, or vendor item #..."
                                                    empty-message="No items available at this location"
                                                />
                                                <InputError :message="completeForm.errors.merge_with_item_id" class="mt-2" />
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Option 3: Create New Item -->
                                <div class="border rounded-lg p-4 transition-all"
                                     :class="completeForm.completion_option === 'create_new'
                                         ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                         : 'border-gray-300 hover:border-indigo-300'">
                                    <div class="flex items-start gap-3">
                                        <input
                                            type="radio"
                                            id="create_new"
                                            :value="'create_new'"
                                            v-model="completeForm.completion_option"
                                            @change="handleCompletionOptionChange('create_new')"
                                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <div class="flex-1">
                                            <label for="create_new" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('create_new')">
                                                Create as New Item
                                            </label>
                                            <p class="mt-1 text-sm text-gray-600">
                                                Create a new item in your inventory with these details.
                                            </p>

                                            <!-- New item creation fields -->
                                            <div v-if="completeForm.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                                <div>
                                                    <InputLabel for="new_item_name" value="Item Name *" />
                                                    <TextInput
                                                        id="new_item_name"
                                                        v-model="completeForm.new_item_name"
                                                        type="text"
                                                        class="mt-1 block w-full"
                                                        required
                                                    />
                                                    <InputError :message="completeForm.errors.new_item_name" class="mt-2" />
                                                </div>

                                                <div class="grid grid-cols-2 gap-3">
                                                    <div>
                                                        <InputLabel for="new_item_sku" value="SKU" />
                                                        <TextInput
                                                            id="new_item_sku"
                                                            v-model="completeForm.new_item_sku"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="completeForm.errors.new_item_sku" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_price" value="Price" />
                                                        <TextInput
                                                            id="new_item_price"
                                                            v-model="completeForm.new_item_price"
                                                            type="number"
                                                            step="0.01"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="completeForm.errors.new_item_price" class="mt-2" />
                                                    </div>
                                                </div>

                                                <div>
                                                    <InputLabel for="new_item_notes" value="Notes" />
                                                    <textarea
                                                        id="new_item_notes"
                                                        v-model="completeForm.new_item_notes"
                                                        rows="2"
                                                        class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                    ></textarea>
                                                    <InputError :message="completeForm.errors.new_item_notes" class="mt-2" />
                                                </div>

                                                <p class="text-xs text-gray-500">
                                                    Fields are pre-filled from the source item. You can modify them as needed.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Submit Button -->
                            <div class="flex justify-end pt-4 border-t">
                                <PrimaryButton
                                    :disabled="completeForm.processing || !allItemsConfigured"
                                    class="px-6 min-h-[44px] w-full sm:w-auto justify-center"
                                >
                                    {{ transfer.status === 'approved' ? 'Complete Transfer' : 'Save Receipt Settings' }}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Transfer Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Transfer Details</h3>
                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <dt class="text-sm font-medium text-gray-500">From</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.source_location?.name || 'Awaiting pairing' }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">To</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.destination_location?.name || 'Awaiting pairing' }}</dd>
                            </div>

                            <!-- Initiation Details -->
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Initiated</dt>
                                <dd class="mt-1 text-sm">
                                    <div class="flex items-center gap-1 text-blue-600">
                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                        </svg>
                                        <span class="font-medium">Created</span>
                                    </div>
                                    <div class="text-gray-900 mt-1">
                                        by {{ transfer.requested_by.name }}
                                    </div>
                                    <div class="text-gray-500 text-xs mt-0.5">
                                        {{ formatDateTime(transfer.created_at) }}
                                    </div>
                                </dd>
                            </div>

                            <div>
                                <dt class="text-sm font-medium text-gray-500">Transfer Mode</dt>
                                <dd class="mt-1">
                                    <span v-if="transfer.is_trusted_transfer" class="inline-flex items-center gap-1 text-sm text-green-600">
                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                        </svg>
                                        Trusted
                                    </span>
                                    <span v-else class="inline-flex items-center gap-1 text-sm text-amber-600">
                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
                                        </svg>
                                        Ad-hoc
                                    </span>
                                </dd>
                            </div>

                            <div v-if="transfer.notes" class="sm:col-span-2">
                                <dt class="text-sm font-medium text-gray-500">Notes</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ transfer.notes }}</dd>
                            </div>

                            <!-- Sender Approval Details -->
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Sender Approval</dt>
                                <dd class="mt-1 text-sm">
                                    <template v-if="transfer.sender_approved_at">
                                        <div class="flex items-center gap-1 text-green-600">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                            </svg>
                                            <span class="font-medium">Approved</span>
                                        </div>
                                        <div class="text-gray-900 mt-1">
                                            {{ transfer.sender_approved_by ? `by ${transfer.sender_approved_by.name}` : 'Approved' }}
                                        </div>
                                        <div class="text-gray-500 text-xs mt-0.5">
                                            {{ formatDateTime(transfer.sender_approved_at) }}
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="flex items-center gap-1 text-amber-600">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span>Awaiting sender approval</span>
                                        </div>
                                    </template>
                                </dd>
                            </div>

                            <!-- Receiver Approval Details -->
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Receiver Approval</dt>
                                <dd class="mt-1 text-sm">
                                    <template v-if="transfer.receiver_approved_at">
                                        <div class="flex items-center gap-1 text-green-600">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                            </svg>
                                            <span class="font-medium">Approved</span>
                                        </div>
                                        <div class="text-gray-900 mt-1">
                                            {{ transfer.receiver_approved_by ? `by ${transfer.receiver_approved_by.name}` : 'Approved' }}
                                        </div>
                                        <div class="text-gray-500 text-xs mt-0.5">
                                            {{ formatDateTime(transfer.receiver_approved_at) }}
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="flex items-center gap-1 text-amber-600">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span>Awaiting receiver approval</span>
                                        </div>
                                    </template>
                                </dd>
                            </div>

                            <!-- Completion Details -->
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Completion Status</dt>
                                <dd class="mt-1 text-sm">
                                    <template v-if="transfer.completed_at">
                                        <div class="flex items-center gap-1 text-green-600">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span class="font-medium">Completed</span>
                                        </div>
                                        <div class="text-gray-500 text-xs mt-0.5">
                                            {{ formatDateTime(transfer.completed_at) }}
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="text-gray-900">
                                            {{ transfer.status.charAt(0).toUpperCase() + transfer.status.slice(1) }}
                                        </div>
                                    </template>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Item Information -->
                <div v-if="transfer.transfer_items && transfer.transfer_items.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Items Being Transferred</h3>

                        <!-- Desktop Table View (hidden on mobile) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Source Item
                                        </th>
                                        <th v-if="transfer.status === 'completed'" scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Destination Item
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Quantity
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Type
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Unit Price
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Total
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="item in transfer.transfer_items" :key="item.id">
                                        <td class="px-6 py-4 text-sm font-medium text-gray-900">
                                            <div>
                                                {{ item.source_item_name || item.source_item?.name || 'N/A' }}
                                            </div>
                                            <div v-if="transfer.status === 'completed' && item.source_item_name" class="text-xs text-gray-500 mt-1">
                                                (at time of transfer)
                                            </div>
                                        </td>
                                        <td v-if="transfer.status === 'completed'" class="px-6 py-4 text-sm text-gray-900">
                                            <div v-if="item.merged && item.destination_item_name">
                                                <div class="flex items-center gap-2">
                                                    <span>{{ item.destination_item_name }}</span>
                                                    <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">
                                                        Merged
                                                    </span>
                                                </div>
                                                <div class="text-xs text-gray-500 mt-1">
                                                    (at time of transfer)
                                                </div>
                                            </div>
                                            <div v-else-if="!item.merged">
                                                <div class="flex items-center gap-2">
                                                    <span>{{ item.destination_item?.name || 'N/A' }}</span>
                                                    <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800">
                                                        New
                                                    </span>
                                                </div>
                                            </div>
                                            <div v-else>
                                                N/A
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                            {{ item.quantity }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <span :class="item.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                                                  class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium">
                                                {{ item.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                                            </span>
                                            <div v-if="item.transfer_type === 'loan' && item.expected_return_at" class="text-xs text-gray-500 mt-1">
                                                Return: {{ new Date(item.expected_return_at).toLocaleDateString() }}
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm" :class="willChargeBeApplied === false ? 'text-gray-400' : 'text-gray-900'">
                                            <template v-if="willChargeBeApplied === false">
                                                <span class="italic">—</span>
                                            </template>
                                            <template v-else>
                                                {{ formatCurrency(item.source_item?.price || null) }}
                                            </template>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm" :class="willChargeBeApplied === false || item.transfer_type === 'loan' ? 'text-gray-400' : 'text-gray-900'">
                                            <template v-if="willChargeBeApplied === false">
                                                <span class="italic">Not charged</span>
                                            </template>
                                            <template v-else-if="item.transfer_type === 'loan'">
                                                <span class="italic">Not charged</span>
                                            </template>
                                            <template v-else>
                                                {{ formatCurrency(item.source_item?.price ? item.source_item.price * item.quantity : null) }}
                                            </template>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden space-y-4">
                            <div
                                v-for="item in transfer.transfer_items"
                                :key="item.id"
                                class="bg-white border border-gray-200 rounded-lg p-4"
                            >
                                <!-- Source Item -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Source Item</span>
                                    <p class="font-semibold text-gray-900">
                                        {{ item.source_item_name || item.source_item?.name || 'N/A' }}
                                    </p>
                                    <p v-if="transfer.status === 'completed' && item.source_item_name" class="text-xs text-gray-500 mt-1">
                                        (at time of transfer)
                                    </p>
                                </div>

                                <!-- Destination Item (if completed) -->
                                <div v-if="transfer.status === 'completed'" class="mb-3">
                                    <span class="text-gray-500 text-xs">Destination Item</span>
                                    <div v-if="item.merged && item.destination_item_name">
                                        <p class="font-medium text-gray-900">{{ item.destination_item_name }}</p>
                                        <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800 mt-1">
                                            Merged
                                        </span>
                                        <p class="text-xs text-gray-500 mt-1">(at time of transfer)</p>
                                    </div>
                                    <div v-else-if="!item.merged">
                                        <p class="font-medium text-gray-900">{{ item.destination_item?.name || 'N/A' }}</p>
                                        <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800 mt-1">
                                            New
                                        </span>
                                    </div>
                                    <p v-else class="font-medium text-gray-900">N/A</p>
                                </div>

                                <!-- Details Grid -->
                                <div class="grid grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <span class="text-gray-500 text-xs">Quantity</span>
                                        <p class="font-medium text-gray-900">{{ item.quantity }}</p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Type</span>
                                        <div>
                                            <span :class="item.transfer_type === 'loan' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'"
                                                  class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium">
                                                {{ item.transfer_type === 'loan' ? 'Loan' : 'Permanent' }}
                                            </span>
                                            <p v-if="item.transfer_type === 'loan' && item.expected_return_at" class="text-xs text-gray-500 mt-1">
                                                Return: {{ new Date(item.expected_return_at).toLocaleDateString() }}
                                            </p>
                                        </div>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Unit Price</span>
                                        <p class="font-medium" :class="willChargeBeApplied === false ? 'text-gray-400 italic' : 'text-gray-900'">
                                            <template v-if="willChargeBeApplied === false">
                                                —
                                            </template>
                                            <template v-else>
                                                {{ formatCurrency(item.source_item?.price || null) }}
                                            </template>
                                        </p>
                                    </div>
                                    <div>
                                        <span class="text-gray-500 text-xs">Total</span>
                                        <p class="font-medium" :class="willChargeBeApplied === false || item.transfer_type === 'loan' ? 'text-gray-400 italic' : 'text-gray-900'">
                                            <template v-if="willChargeBeApplied === false">
                                                Not charged
                                            </template>
                                            <template v-else-if="item.transfer_type === 'loan'">
                                                Not charged
                                            </template>
                                            <template v-else>
                                                {{ formatCurrency(item.source_item?.price ? item.source_item.price * item.quantity : null) }}
                                            </template>
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Join Link & QR Code Section (for ad-hoc transfers, only visible to initiator) -->
                <div v-if="!transfer.is_trusted_transfer && transfer.join_token && transfer.status === 'pending' && isInitiator()" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Share Transfer</h3>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <!-- QR Code -->
                            <div class="flex flex-col items-center">
                                <p class="text-sm text-gray-600 mb-4 text-center">Scan this QR code to join the transfer:</p>
                                <div class="bg-white p-4 rounded-lg border-2 border-gray-200">
                                    <QrcodeVue
                                        v-if="transfer.join_url"
                                        :value="transfer.join_url"
                                        :size="200"
                                        level="M"
                                    />
                                </div>
                            </div>

                            <!-- Link -->
                            <div class="flex flex-col justify-center">
                                <p class="text-sm text-gray-600 mb-2">Or share this link:</p>
                                <div class="flex items-center gap-2 mb-4">
                                    <input
                                        type="text"
                                        :value="transfer.join_url"
                                        readonly
                                        class="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm bg-gray-50"
                                    />
                                    <button
                                        @click="copyJoinLink"
                                        class="px-4 py-2 bg-indigo-600 text-white text-sm rounded-md hover:bg-indigo-700"
                                    >
                                        Copy
                                    </button>
                                </div>
                                <p v-if="!isJoinTokenExpired()" class="text-xs text-gray-500">
                                    Link expires: {{ new Date(transfer.join_token_expires_at!).toLocaleString() }}
                                </p>
                                <p v-else class="text-xs text-red-500">
                                    Link has expired
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Approval Status (for pending transfers requiring approval, hidden when unified section is shown) -->
                <div v-if="transfer.status === 'pending' && !needsUnifiedReceiverApproval" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Approval Status</h3>

                        <!-- Initiation Info -->
                        <div class="mb-4 pb-4 border-b border-gray-200">
                            <p class="text-sm text-gray-600">
                                Initiated by <span class="font-medium text-gray-900">{{ transfer.requested_by.name }}</span> on {{ formatDateTime(transfer.created_at) }}
                            </p>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div class="p-4 rounded-lg" :class="transfer.sender_approved_at ? 'bg-green-50 border border-green-200' : 'bg-gray-50 border border-gray-200'">
                                <div class="flex items-center gap-2">
                                    <svg v-if="transfer.sender_approved_at" class="h-5 w-5 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                    </svg>
                                    <svg v-else class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span class="font-medium" :class="transfer.sender_approved_at ? 'text-green-700' : 'text-gray-600'">
                                        Sender ({{ transfer.source_location?.name || 'Awaiting pairing' }})
                                    </span>
                                </div>
                                <template v-if="transfer.sender_approved_at">
                                    <p class="text-sm text-green-600 mt-1">
                                        Approved {{ transfer.sender_approved_by ? `by ${transfer.sender_approved_by.name}` : '' }}
                                    </p>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ formatDateTime(transfer.sender_approved_at) }}
                                    </p>
                                </template>
                                <p v-else class="text-sm text-gray-500 mt-1">Awaiting approval</p>
                            </div>
                            <div class="p-4 rounded-lg" :class="transfer.receiver_approved_at ? 'bg-green-50 border border-green-200' : 'bg-gray-50 border border-gray-200'">
                                <div class="flex items-center gap-2">
                                    <svg v-if="transfer.receiver_approved_at" class="h-5 w-5 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                    </svg>
                                    <svg v-else class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span class="font-medium" :class="transfer.receiver_approved_at ? 'text-green-700' : 'text-gray-600'">
                                        Receiver ({{ transfer.destination_location?.name || 'Awaiting pairing' }})
                                    </span>
                                </div>
                                <template v-if="transfer.receiver_approved_at">
                                    <p class="text-sm text-green-600 mt-1">
                                        Approved {{ transfer.receiver_approved_by ? `by ${transfer.receiver_approved_by.name}` : '' }}
                                    </p>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ formatDateTime(transfer.receiver_approved_at) }}
                                    </p>
                                </template>
                                <p v-else class="text-sm text-gray-500 mt-1">Awaiting approval</p>
                            </div>
                        </div>

                        <!-- Price Override Status (for trusted transfers with pricing) -->
                        <div v-if="pricingEnabled && transfer.price_overridden" class="mt-4 p-4 rounded-lg" :class="transfer.price_override_approved ? 'bg-green-50 border border-green-200' : (transfer.awaiting_price_override_approval ? 'bg-amber-50 border border-amber-200' : 'bg-gray-50 border border-gray-200')">
                            <div class="flex items-center gap-2">
                                <svg v-if="transfer.price_override_approved" class="h-5 w-5 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                <svg v-else-if="transfer.awaiting_price_override_approval" class="h-5 w-5 text-amber-500 animate-pulse" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <svg v-else class="h-5 w-5 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                <span class="font-medium" :class="transfer.price_override_approved ? 'text-green-700' : (transfer.awaiting_price_override_approval ? 'text-amber-700' : 'text-red-700')">
                                    Price Override
                                </span>
                            </div>
                            <div class="mt-2 text-sm">
                                <p v-if="transfer.price_override_approved" class="text-green-600">
                                    Receiver approved the proposed price of {{ formatCurrency(transfer.override_charge_amount) }}
                                </p>
                                <p v-else-if="transfer.awaiting_price_override_approval" class="text-amber-600">
                                    Sender proposed {{ formatCurrency(transfer.override_charge_amount) }} (originally {{ formatCurrency(transfer.calculated_charge_amount) }}). Awaiting receiver approval.
                                </p>
                                <p v-else class="text-red-600">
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
                                    <p class="text-sm text-blue-700">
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
                                    <p class="text-sm text-blue-700">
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
                                         class="border rounded-lg p-4 cursor-pointer transition-all bg-white"
                                         :class="receiverApprovalForm.completion_option === 'merge_suggested'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'"
                                         @click="handleReceiverApprovalOptionChange('merge_suggested')">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_merge_suggested"
                                                :value="'merge_suggested'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('merge_suggested')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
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
                                         class="border rounded-lg p-4 transition-all bg-white"
                                         :class="receiverApprovalForm.completion_option === 'merge_manual'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_merge_manual"
                                                :value="'merge_manual'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('merge_manual')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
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
                                    <div class="border rounded-lg p-4 transition-all bg-white"
                                         :class="receiverApprovalForm.completion_option === 'create_new'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="receiver_create_new"
                                                :value="'create_new'"
                                                v-model="receiverApprovalForm.completion_option"
                                                @change="handleReceiverApprovalOptionChange('create_new')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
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
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            rows="2"
                                                        ></textarea>
                                                        <InputError :message="receiverApprovalForm.errors.new_item_notes" class="mt-2" />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="flex justify-end gap-3 mt-6 pt-4 border-t">
                                    <button
                                        type="button"
                                        @click="showReceiptConfigInApproval = false"
                                        class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50"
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
                <div v-if="transfer.is_trusted_transfer" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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
                                <p class="text-2xl font-semibold" :class="trustAccountBalance !== null && trustAccountBalance >= 0 ? 'text-green-600' : 'text-red-600'">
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
                                <svg class="h-5 w-5 text-amber-600 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="text-sm">
                                    <p class="font-medium text-amber-800">Price Override Details</p>
                                    <p class="text-amber-700 mt-1">
                                        The sender proposed a different price for this transfer, which was approved by the receiver.
                                    </p>
                                    <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-amber-800">
                                        <span>
                                            <span class="text-amber-600">Original:</span>
                                            <span class="line-through">{{ formatCurrency(transfer.calculated_charge_amount) }}</span>
                                        </span>
                                        <span>
                                            <span class="text-amber-600">Final:</span>
                                            <span class="font-semibold">{{ formatCurrency(transfer.override_charge_amount) }}</span>
                                        </span>
                                        <span v-if="priceDifference !== null">
                                            <span class="text-amber-600">Difference:</span>
                                            <span :class="priceDifference > 0 ? 'text-red-600' : 'text-green-600'">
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
                <div v-if="canApprove" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            Approve Transfer
                            <span v-if="isGlobalAdmin && !isSource" class="text-sm font-normal text-indigo-600">(Admin Override)</span>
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
                <div v-if="canCancel && transfer.status === 'pending'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Cancel Request</h3>
                        <p class="text-sm text-gray-600 mb-4">You can cancel this transfer request if it's no longer needed.</p>
                        <SecondaryButton @click="cancel" class="min-h-[44px]">Cancel Request</SecondaryButton>
                    </div>
                </div>
                <!-- Source can cancel approved transfers -->
                <div v-if="canCancel && transfer.status === 'approved'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Transfer Status</h3>
                        <p class="text-sm text-gray-600 mb-4">This transfer has been approved and is waiting to be completed by the destination.</p>
                        <SecondaryButton @click="cancel" class="min-h-[44px]">Cancel Transfer</SecondaryButton>
                    </div>
                </div>

                <!-- Loan Return Actions (Source can mark as returned) -->
                <div v-if="transfer.status === 'completed' && transfer.effective_transfer_type === 'loan' && transfer.source_location_id === location.id" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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

