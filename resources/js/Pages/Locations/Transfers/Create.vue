<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import type { SearchableOption } from '@/Components/SearchableSelect.vue';
import Modal from '@/Components/Modal.vue';
import { ref, watch, computed, onMounted, nextTick } from 'vue';
import type { PageProps } from '@/types';

interface Location {
    id: number;
    name: string;
}

interface TrustedLocation {
    id: number;
    name: string;
    charge_setting: 'always' | 'ask' | 'never'; // How this location charges when they send items
    current_location_charge_setting: 'always' | 'ask' | 'never'; // How current location charges when sending to this location
}

interface VendorPivot {
    item_id: number;
    vendor_id: number;
    item_number: string | null;
    vendor_sku: string | null;
    product_link: string | null;
    preference: string | null;
}

interface Vendor {
    id: number;
    name: string;
    pivot: VendorPivot;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    available_quantity?: number;
    checked_out_quantity?: number;
    price?: number | null;
    notes?: string | null;
    consumable?: boolean;
    vendors?: Vendor[];
    vendor_item_numbers?: string[];
}

interface SelectedItem {
    item_id: number;
    quantity: number;
    item: Item;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
}

interface DraftData {
    timestamp: number;
    selected_location_id: number | null;
    direction: 'incoming' | 'outgoing';
    use_pairing_code: boolean;
    other_location_id: number | null;
    selectedItems: {
        item_id: number;
        quantity: number;
        transfer_type: 'permanent' | 'loan';
        expected_return_at: string;
    }[];
    notes: string;
    charge_applied: boolean;
    // Pending item state (item selected but not yet added)
    pending_item: {
        item_id: number | string | null;
        quantity: number;
        transfer_type: 'permanent' | 'loan';
        expected_return_at: string;
    } | null;
}

interface EligibleLocation {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    items: Item[];
    // Note: This is named differently from the shared 'trustedLocations' prop (for navigation browsing)
    // to avoid prop collision. This contains ALL trusted partners for transfer purposes.
    trustedPartnersForTransfer: TrustedLocation[];
    eligibleLocations: EligibleLocation[];
    preselectedItemId?: number | null;
    // For incoming transfer pre-selection (from trusted inventory browsing)
    preselectedDirection?: 'incoming' | null;
    preselectedOtherLocationId?: number | null;
    preselectedSourceItemId?: number | null;
    preselectedSourceLocation?: TrustedLocation | null;
    // For shopping cart pre-selection
    preselectedCartItems?: string | null;
}>();

// Get page props for authenticated user
const page = usePage<PageProps>();
const userId = computed(() => page.props.auth.user?.id);

// Draft state management
const draftRestored = ref(false); // Indicates a draft was restored (for UI notification)
const isRestoringDraft = ref(false); // Indicates restoration is in progress (prevents auto-save during restore)
const showDraftNotification = ref(false);
const draftSaveTimestamp = ref<number | null>(null);
const showDraftSaveIndicator = ref(false);
const pendingDraftRestore = ref<DraftData | null>(null); // Track draft waiting for items to load

// Compute draft storage key
const draftStorageKey = computed(() => {
    if (!userId.value) return null;
    return `transfer_draft_${props.location.id}_${userId.value}`;
});

// Determine if we should pre-select the location based on navigation context
// Don't pre-select if coming from cross-location context (trusted inventory browsing)
const shouldPreSelectLocation = !props.preselectedDirection;

// Track available items based on direction
// Start with empty arrays if no location is pre-selected (cross-location context)
const availableItems = ref<Item[]>(shouldPreSelectLocation ? props.items : []);
const loadingItems = ref(false);

// Track trusted partners for transfer (can change when location changes)
// This is a local ref that gets updated when user switches locations in the form.
// For incoming pre-selection, start with the preselected source location
// Otherwise, start with empty array if no location is pre-selected (cross-location context)
const trustedPartnersForTransfer = ref<TrustedLocation[]>(
    props.preselectedSourceLocation
        ? [props.preselectedSourceLocation]
        : (shouldPreSelectLocation ? props.trustedPartnersForTransfer : [])
);

// Convert items to SearchableOption format with all vendor item numbers
const searchableItems = computed<SearchableOption[]>(() => {
    return availableItems.value
        // Filter out items with 0 available quantity
        .filter(item => {
            const availableQty = item.available_quantity ?? item.quantity_on_hand;
            return availableQty > 0;
        })
        .map(item => {
            // Collect all vendor item numbers and SKUs from the pivot table for this item
            const vendorItemNumbers: string[] = [];
            item.vendors?.forEach(v => {
                if (v.pivot?.item_number) vendorItemNumbers.push(v.pivot.item_number);
                if (v.pivot?.vendor_sku) vendorItemNumbers.push(v.pivot.vendor_sku);
            });

            return {
                id: item.id,
                name: item.name,
                sku: item.sku,
                vendor_item_numbers: vendorItemNumbers, // Array of all vendor item numbers and SKUs
                quantity_on_hand: item.quantity_on_hand,
                available_quantity: item.available_quantity,
                price: item.price,
                notes: item.notes,
                consumable: item.consumable,
                vendors: item.vendors
            };
        });
});

// Track suggested matches and destination items for incoming transfers
const suggestedMatch = ref<any>(null);
const destinationItems = ref<Item[]>([]);
const loadingMatches = ref(false);

// Multi-item selection support
const selectedItems = ref<SelectedItem[]>([]);
const currentItemId = ref<number | string | null>(props.preselectedItemId ?? null);
const currentQuantity = ref<number>(1);
const currentTransferType = ref<'permanent' | 'loan'>('permanent');
const currentExpectedReturnAt = ref<string>('');

// Track if cart items have been parsed
const hasAppliedCartItems = ref(false);

// Parse cart items from query parameter
const parseCartItems = (): SelectedItem[] => {
    if (!props.preselectedCartItems || hasAppliedCartItems.value) return [];

    try {
        const cartData = JSON.parse(decodeURIComponent(props.preselectedCartItems));
        const parsedItems: SelectedItem[] = [];

        for (const cartItem of cartData) {
            const item = availableItems.value.find(i => i.id === cartItem.item_id);
            if (!item) continue;

            // Validate quantity against available stock
            const availableQty = item.available_quantity ?? item.quantity_on_hand;
            const quantity = Math.min(cartItem.quantity, availableQty);

            if (quantity > 0) {
                parsedItems.push({
                    item_id: item.id,
                    quantity: quantity,
                    item: item,
                    transfer_type: item.consumable === false ? 'loan' : 'permanent',
                    expected_return_at: '',
                });
            }
        }

        hasAppliedCartItems.value = true;
        return parsedItems;
    } catch (error) {
        console.error('Failed to parse cart items:', error);
        return [];
    }
};

// Get current item for quantity validation
const currentItem = computed(() => {
    if (!currentItemId.value) return null;
    return availableItems.value.find(item => item.id === Number(currentItemId.value));
});

// Compute max available quantity for currently selected item
const maxAvailableQuantity = computed(() => {
    if (!currentItem.value) return null;
    const baseQty = currentItem.value.available_quantity ?? currentItem.value.quantity_on_hand;
    // Subtract any quantity already added for this item
    const alreadyAdded = selectedItems.value
        .filter(si => si.item_id === currentItem.value!.id)
        .reduce((sum, si) => sum + si.quantity, 0);
    return baseQty - alreadyAdded;
});

// Client-side quantity validation for current selection
const quantityError = computed<string | undefined>(() => {
    if (!currentItem.value || !currentQuantity.value) return undefined;
    const max = maxAvailableQuantity.value;
    if (max !== null && currentQuantity.value > max) {
        return `Cannot transfer ${currentQuantity.value} units. Only ${max} units available.`;
    }
    return undefined;
});

// Legacy support: Track selected item for single-item mode (backwards compatibility)
const selectedItem = computed(() => {
    if (!form.item_id) return null;
    return availableItems.value.find(item => item.id === Number(form.item_id));
});

// Check if the "Add an item" form is filled out and valid (will be auto-added on submit)
const hasValidPendingItem = computed(() => {
    return currentItemId.value &&
           currentQuantity.value > 0 &&
           !quantityError.value;
});

// Check if we have items to transfer (either already added or pending to be auto-added)
const hasItemsToTransfer = computed(() => {
    return selectedItems.value.length > 0 || hasValidPendingItem.value;
});

// Charge preference modal
const showChargeModal = ref(false);

// Price confirmation modal state
const showPriceConfirmModal = ref(false);
const priceOverrideEnabled = ref(false);
const priceOverrideValue = ref('');

// Validation modal state
const showValidationModal = ref(false);
const validationRemovedItems = ref<string[]>([]);
const validationAdjustedItems = ref<string[]>([]);

const selectedTrustedLocation = computed(() => {
    if (!form.other_location_id) return null;
    // Use optional chaining to prevent errors if trustedPartnersForTransfer is undefined during loading
    return trustedPartnersForTransfer.value?.find(loc => loc.id === Number(form.other_location_id)) ?? null;
});

// Get the sender's charge setting based on transfer direction
// The sender always controls whether to charge, regardless of who initiated
const senderChargeSetting = computed(() => {
    if (form.use_pairing_code) return null;

    if (form.direction === 'outgoing') {
        // Current location is sending, use current location's charge setting for this specific destination
        return selectedTrustedLocation.value?.current_location_charge_setting ?? null;
    } else {
        // Other location is sending, use their charge setting
        return selectedTrustedLocation.value?.charge_setting ?? null;
    }
});

const shouldPromptForCharge = computed(() => {
    // Only prompt when current location is the sender (outgoing transfers)
    // For incoming requests, the sender will be prompted when they process the transfer
    return !form.use_pairing_code &&
           form.direction === 'outgoing' &&
           senderChargeSetting.value === 'ask';
});

// Check if price confirmation should be shown (sender-initiated with 'always' charge setting)
const shouldShowPriceConfirmation = computed(() => {
    return !form.use_pairing_code &&
           form.direction === 'outgoing' &&
           senderChargeSetting.value === 'always' &&
           selectedItemsTotal.value > 0;
});

// Add item to the selection
const addItem = () => {
    if (!currentItemId.value || !currentQuantity.value || quantityError.value) return;
    const item = availableItems.value.find(i => i.id === Number(currentItemId.value));
    if (!item) return;

    // Check if item already in list with same transfer type - if so, just add quantity
    const existing = selectedItems.value.find(
        si => si.item_id === item.id && si.transfer_type === currentTransferType.value
    );
    if (existing) {
        // Add to existing quantity (same item, same type)
        existing.quantity += currentQuantity.value;
    } else {
        selectedItems.value.push({
            item_id: item.id,
            quantity: currentQuantity.value,
            item: item,
            transfer_type: currentTransferType.value,
            expected_return_at: currentTransferType.value === 'loan' ? currentExpectedReturnAt.value : '',
        });
    }

    // Reset selection
    currentItemId.value = null;
    currentQuantity.value = 1;
    currentTransferType.value = 'permanent';
    currentExpectedReturnAt.value = '';
};

// Remove item from selection
const removeItem = (index: number) => {
    selectedItems.value.splice(index, 1);
};

// Update quantity of a selected item
const updateItemQuantity = (index: number, qty: number) => {
    const selected = selectedItems.value[index];
    if (!selected) return;
    const baseQty = selected.item.available_quantity ?? selected.item.quantity_on_hand;
    selected.quantity = Math.min(Math.max(1, qty), baseQty);
};

// Update transfer type of a selected item
const updateItemTransferType = (index: number, transferType: 'permanent' | 'loan') => {
    const selected = selectedItems.value[index];
    if (!selected) return;

    selected.transfer_type = transferType;

    // Clear expected return date when switching to permanent
    if (transferType === 'permanent') {
        selected.expected_return_at = '';
    }
};

// Get total quantity of all selected items
const totalSelectedQuantity = computed(() =>
    selectedItems.value.reduce((sum, si) => sum + si.quantity, 0)
);

// Format currency
const formatCurrency = (amount: number | null): string => {
    if (amount === null) return 'N/A';
    return new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(amount);
};

// Calculate running total value of selected items (only permanent transfers, loans are excluded from charges)
const selectedItemsTotal = computed(() => {
    let total = 0;

    // Add value of items already in the selected list (only permanent transfers)
    for (const selected of selectedItems.value) {
        if (selected.transfer_type === 'permanent' && selected.item.price !== null && selected.item.price !== undefined) {
            total += selected.item.price * selected.quantity;
        }
    }

    // Add value of pending item (if valid, has price, and is permanent transfer)
    if (hasValidPendingItem.value && currentItem.value?.price && currentTransferType.value === 'permanent') {
        total += currentItem.value.price * currentQuantity.value;
    }

    return total;
});

// Check if we should show the running total
const shouldShowRunningTotal = computed(() => {
    return !form.use_pairing_code &&
           senderChargeSetting.value &&
           (selectedItems.value.length > 0 || hasValidPendingItem.value) &&
           selectedItemsTotal.value > 0;
});

// Selected location for multi-location users
// Conditionally pre-select based on navigation context (determined earlier)
const selectedLocationId = ref<number | null>(shouldPreSelectLocation ? props.location.id : null);

// Show location selector if:
// 1. User has 2+ eligible locations, OR
// 2. There's a preselected source location (force user to select initiating location)
const showLocationSelector = computed(() => {
    return props.eligibleLocations.length >= 2 || props.preselectedSourceLocation !== null;
});

// Determine initial direction: incoming pre-selection takes precedence, then outgoing pre-selection, default to incoming
const initialDirection = props.preselectedDirection ?? (props.preselectedItemId ? 'outgoing' : 'incoming');
// For outgoing, use preselectedItemId; for incoming, we'll set the item after items are loaded
const initialItemId = props.preselectedItemId ? String(props.preselectedItemId) : '';
// Pre-select the other location for incoming transfers
const initialOtherLocationId = props.preselectedOtherLocationId ? String(props.preselectedOtherLocationId) : '';

const form = useForm({
    selected_location_id: selectedLocationId.value ?? '', // Use empty string for null to work with select element
    direction: initialDirection as 'outgoing' | 'incoming',
    other_location_id: initialOtherLocationId,
    use_pairing_code: false,
    item_id: initialItemId, // Legacy single-item support
    items: [] as { item_id: number; quantity: number }[], // Multi-item support
    quantity: 1, // Legacy single-item support
    transfer_type: 'permanent',
    expected_return_at: '',
    notes: '',
    charge_applied: false, // Whether to charge the other party for this transfer
    // Price confirmation fields (for sender-initiated transfers with pricing)
    calculated_charge_amount: null as number | null,
    override_charge_amount: null as number | null,
    price_confirmed: false,
    // Receipt configuration (for incoming transfers - legacy single item)
    completion_option: 'create_new' as 'merge_suggested' | 'merge_manual' | 'create_new',
    merge_with_item_id: null as number | null,
    new_item_name: '',
    new_item_sku: '',
    new_item_price: '',
    new_item_notes: '',
});

// ============================================================================
// Draft/Auto-Save Helper Functions
// ============================================================================

/**
 * Save current form state to localStorage as a draft
 */
const saveDraft = () => {
    if (!draftStorageKey.value) return;

    const draftData: DraftData = {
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
        })),
        notes: form.notes,
        charge_applied: form.charge_applied,
        // Save pending item state (item selected but not yet added)
        pending_item: currentItemId.value ? {
            item_id: currentItemId.value,
            quantity: currentQuantity.value,
            transfer_type: currentTransferType.value,
            expected_return_at: currentExpectedReturnAt.value,
        } : null,
    };

    try {
        localStorage.setItem(draftStorageKey.value, JSON.stringify(draftData));
        draftSaveTimestamp.value = Date.now();

        // Show save indicator briefly
        showDraftSaveIndicator.value = true;
        setTimeout(() => {
            showDraftSaveIndicator.value = false;
        }, 2000);
    } catch (error) {
        console.error('Failed to save draft:', error);
    }
};

/**
 * Load draft from localStorage and validate items
 */
const loadDraft = (): DraftData | null => {
    if (!draftStorageKey.value) return null;

    try {
        const draftJson = localStorage.getItem(draftStorageKey.value);
        if (!draftJson) return null;

        const draft: DraftData = JSON.parse(draftJson);

        // Check if draft is expired (older than 24 hours)
        const age = Date.now() - draft.timestamp;
        const maxAge = 24 * 60 * 60 * 1000; // 24 hours in milliseconds
        if (age > maxAge) {
            clearDraft();
            return null;
        }

        return draft;
    } catch (error) {
        console.error('Failed to load draft:', error);
        return null;
    }
};

/**
 * Clear draft from localStorage and reset entire form to initial state
 */
const clearDraft = () => {
    if (!draftStorageKey.value) return;

    try {
        // Remove draft from localStorage
        localStorage.removeItem(draftStorageKey.value);

        // Reset UI state flags
        showDraftNotification.value = false;
        draftRestored.value = false;

        // Clear selected items array
        selectedItems.value = [];

        // Reset form fields to initial values
        form.direction = initialDirection as 'outgoing' | 'incoming';
        form.other_location_id = '';
        form.use_pairing_code = false;
        form.notes = '';
        form.charge_applied = false;
        form.calculated_charge_amount = null;
        form.override_charge_amount = null;
        form.price_confirmed = false;

        // Clear pending item state (item selected but not yet added)
        currentItemId.value = null;
        currentQuantity.value = 1;
        currentTransferType.value = 'permanent';
        currentExpectedReturnAt.value = '';
    } catch (error) {
        console.error('Failed to clear draft:', error);
    }
};

/**
 * Validate draft items against current available items
 * Returns validated items and lists of removed/adjusted items
 */
const validateDraftItems = (draftItems: DraftData['selectedItems']): {
    validatedItems: SelectedItem[];
    removedItems: string[];
    adjustedItems: string[];
} => {
    const validatedItems: SelectedItem[] = [];
    const removedItems: string[] = [];
    const adjustedItems: string[] = [];

    for (const draftItem of draftItems) {
        const item = availableItems.value.find(i => i.id === draftItem.item_id);

        if (!item) {
            // Item no longer exists
            removedItems.push(`Item ID ${draftItem.item_id}`);
            continue;
        }

        const availableQty = item.available_quantity ?? item.quantity_on_hand;

        if (availableQty <= 0) {
            // Item no longer available
            removedItems.push(item.name);
            continue;
        }

        let finalQuantity = draftItem.quantity;
        if (draftItem.quantity > availableQty) {
            // Quantity exceeds available stock - adjust it
            finalQuantity = availableQty;
            adjustedItems.push(`${item.name}: reduced from ${draftItem.quantity} to ${availableQty}`);
        }

        validatedItems.push({
            item_id: item.id,
            quantity: finalQuantity,
            item: item,
            transfer_type: draftItem.transfer_type,
            expected_return_at: draftItem.expected_return_at,
        });
    }

    return { validatedItems, removedItems, adjustedItems };
};

/**
 * Restore draft to form state (Phase 1: Restore form metadata only)
 * Items will be restored in Phase 2 after availableItems updates
 */
const restoreDraft = (draft: DraftData) => {
    // Set flag to prevent auto-save during restoration
    isRestoringDraft.value = true;

    // Store draft for Phase 2 restoration
    pendingDraftRestore.value = draft;

    // Phase 1: Restore form fields (this triggers the watcher to load items)
    if (draft.selected_location_id) {
        selectedLocationId.value = draft.selected_location_id;
    }
    form.direction = draft.direction;
    form.use_pairing_code = draft.use_pairing_code;
    form.other_location_id = draft.other_location_id ? String(draft.other_location_id) : '';
    form.notes = draft.notes;
    form.charge_applied = draft.charge_applied;

    // Restore pending item state (if any)
    if (draft.pending_item) {
        currentItemId.value = draft.pending_item.item_id;
        currentQuantity.value = draft.pending_item.quantity;
        currentTransferType.value = draft.pending_item.transfer_type;
        currentExpectedReturnAt.value = draft.pending_item.expected_return_at;
    }

    // Phase 2 will happen in the availableItems watcher below
};

/**
 * Complete draft restoration (Phase 2: Restore selected items after items are loaded)
 */
const completeDraftRestore = (draft: DraftData) => {
    // Validate and restore selected items
    const { validatedItems, removedItems, adjustedItems } = validateDraftItems(draft.selectedItems);
    selectedItems.value = validatedItems;

    // Show validation warnings if any items were removed or adjusted
    if (removedItems.length > 0 || adjustedItems.length > 0) {
        validationRemovedItems.value = removedItems;
        validationAdjustedItems.value = adjustedItems;
        showValidationModal.value = true;
    }

    draftRestored.value = true;
    showDraftNotification.value = true;
    pendingDraftRestore.value = null; // Clear pending flag

    // Re-enable auto-save after restoration is complete
    // Use a longer delay to ensure all reactive updates and watchers have fully settled
    // This prevents auto-save from triggering during the restoration process
    setTimeout(() => {
        isRestoringDraft.value = false;
    }, 1000); // 1 second delay to ensure restoration is fully complete
};

/**
 * Check if we should restore draft (no pre-selection props present)
 */
const shouldRestoreDraft = (): boolean => {
    return !props.preselectedCartItems &&
           !props.preselectedItemId &&
           !props.preselectedDirection &&
           !props.preselectedOtherLocationId;
};

/**
 * Check if a draft exists in localStorage
 */
const hasDraft = computed(() => {
    if (!draftStorageKey.value) return false;
    try {
        return localStorage.getItem(draftStorageKey.value) !== null;
    } catch {
        return false;
    }
});

// Check if there are any trusted partners for transfer
// Either when a location is selected, or when we have a preselected source location
const hasTrustedPartnersForTransfer = computed(() => {
    if (props.preselectedSourceLocation) return true;
    if (!selectedLocationId.value) return false;
    return (trustedPartnersForTransfer.value?.length ?? 0) > 0;
});

// Check if a location has been selected
const hasSelectedLocation = computed(() => {
    return selectedLocationId.value !== null;
});

// Track if we've applied the preselected source item (to avoid resetting it)
const hasAppliedPreselectedSourceItem = ref(false);

// Store initial items for reuse when switching back to outgoing
// Start with empty array if no location is pre-selected (cross-location context)
const initialItems = ref<Item[]>(shouldPreSelectLocation ? props.items : []);

// Watch for direction or location changes to load appropriate items
watch([() => form.direction, () => form.other_location_id, () => form.use_pairing_code, selectedLocationId], async ([direction, otherLocationId, usePairingCode, currentLocationId]) => {
    // Only reset item if not preselected (outgoing) and not a preselected incoming transfer
    const isPreselectedIncoming = props.preselectedDirection === 'incoming' && props.preselectedSourceItemId;
    if (!props.preselectedItemId && !(isPreselectedIncoming && !hasAppliedPreselectedSourceItem.value)) {
        form.item_id = '';
    }

    if (usePairingCode) {
        // For pairing code transfers, use current location's items for outgoing, empty for incoming
        // Use initialItems which gets updated when location changes
        availableItems.value = direction === 'outgoing' ? initialItems.value : [];
    } else if (direction === 'outgoing') {
        // Outgoing: use current location's items
        availableItems.value = initialItems.value;
    } else if (direction === 'incoming' && otherLocationId) {
        // Incoming from trusted location: fetch items from the source location
        // Only fetch if we have a selected location (required for the route)
        if (!selectedLocationId.value) {
            // No location selected yet - clear items and wait for location selection
            availableItems.value = [];
            return;
        }

        loadingItems.value = true;
        try {
            const response = await fetch(
                route('locations.transfers.items-from', {
                    location: selectedLocationId.value,
                    sourceLocation: otherLocationId,
                })
            );
            if (response.ok) {
                const fetchedItems = await response.json();
                availableItems.value = fetchedItems;

                // Apply preselected source item if this is the preselected location
                if (props.preselectedSourceItemId &&
                    props.preselectedOtherLocationId === Number(otherLocationId) &&
                    !hasAppliedPreselectedSourceItem.value) {
                    // Verify the item exists in the fetched items
                    const preselectedItem = fetchedItems.find((item: Item) => item.id === props.preselectedSourceItemId);
                    if (preselectedItem) {
                        currentItemId.value = props.preselectedSourceItemId;
                        hasAppliedPreselectedSourceItem.value = true;
                    }
                }
            } else {
                availableItems.value = [];
            }
        } catch (error) {
            console.error('Failed to fetch items:', error);
            availableItems.value = [];
        } finally {
            loadingItems.value = false;
        }
    } else {
        availableItems.value = [];
    }
}, { immediate: true });

// Watch availableItems to parse cart items when loaded
watch(availableItems, (newItems) => {
    if (newItems.length > 0 && props.preselectedCartItems && !hasAppliedCartItems.value) {
        const parsedItems = parseCartItems();
        if (parsedItems.length > 0) {
            selectedItems.value = parsedItems;
        }
    }
}, { immediate: true });

// Watch availableItems to complete draft restoration (Phase 2)
watch(availableItems, (newItems) => {
    if (pendingDraftRestore.value) {
        const draft = pendingDraftRestore.value;

        // For outgoing transfers, wait for items to be loaded
        // For incoming transfers, items might be empty initially until other_location_id is set
        const shouldComplete = draft.direction === 'outgoing'
            ? newItems.length > 0
            : (draft.other_location_id ? newItems.length > 0 : true);

        if (shouldComplete) {
            completeDraftRestore(draft);
        }
    }
}, { immediate: false });

// Watch for selected location changes (for multi-location users)
// Fetch new location data via API to preserve form state
watch(selectedLocationId, async (newLocationId, oldLocationId) => {
    // Skip if no location is selected (null or empty)
    if (!newLocationId) {
        // Clear items when no location is selected
        availableItems.value = [];
        initialItems.value = [];

        // Only clear trusted partners if we don't have a preselected source location
        if (!props.preselectedSourceLocation) {
            trustedPartnersForTransfer.value = [];
        }
        return;
    }

    // Only fetch if the location actually changed and it's not the initial load with pre-selected location
    // For initial load with pre-selected location, data is already provided by the backend
    const isInitialLoadWithPreselect = oldLocationId === undefined && shouldPreSelectLocation;
    if (newLocationId !== oldLocationId && !isInitialLoadWithPreselect) {
        loadingItems.value = true;
        try {
            const response = await fetch(
                route('locations.transfers.location-data', { location: newLocationId })
            );
            if (response.ok) {
                const data = await response.json();

                // Update trusted partners for the new location
                // Use fallback to empty array to prevent .find() errors if API response is malformed
                trustedPartnersForTransfer.value = data.trustedPartnersForTransfer ?? [];

                // Update initial items (used for outgoing transfers)
                initialItems.value = data.items;

                // Update items based on current direction
                if (form.use_pairing_code) {
                    // For pairing code transfers, use new location's items for outgoing, empty for incoming
                    availableItems.value = form.direction === 'outgoing' ? data.items : [];
                } else if (form.direction === 'outgoing') {
                    // Outgoing: use new location's items
                    availableItems.value = data.items;
                } else if (form.direction === 'incoming' && form.other_location_id) {
                    // Incoming: items will be fetched by the direction/other_location_id watcher
                    // Don't clear items here to avoid race condition - let the watcher handle it
                    // The watcher will re-run because selectedLocationId is in its watch array
                } else {
                    availableItems.value = [];
                }

                // Update form's selected_location_id
                form.selected_location_id = newLocationId;

                // Note: We intentionally do NOT reset:
                // - form.direction (incoming/outgoing)
                // - form.use_pairing_code (trusted vs pairing code)
                // - selectedItems (user's selected items)
                // - form.other_location_id (selected destination/source)
                // - Any other form fields
                // This preserves the user's work when switching locations
            } else {
                console.error('Failed to fetch location data');
                availableItems.value = [];
                trustedPartnersForTransfer.value = [];
            }
        } catch (error) {
            console.error('Error fetching location data:', error);
            availableItems.value = [];
            trustedPartnersForTransfer.value = [];
        } finally {
            loadingItems.value = false;
        }
    }
});

// Reset location when switching to pairing code mode
watch(() => form.use_pairing_code, (usePairingCode) => {
    if (usePairingCode) {
        form.other_location_id = '';
    }
});

// Fetch suggested matches when item is selected for incoming transfers
watch(() => form.item_id, async (itemId) => {
    // Only fetch matches for incoming transfers from trusted locations
    if (form.direction === 'incoming' && itemId && !form.use_pairing_code) {
        loadingMatches.value = true;
        console.log('[Receipt Config] Fetching suggested matches for item:', itemId);
        try {
            const response = await window.axios.post(
                route('locations.transfers.suggested-matches', props.location.id),
                {
                    source_item_id: itemId,
                }
            );

            const data = response.data;
            console.log('[Receipt Config] API Response:', data);
            suggestedMatch.value = data.suggestedMatch;
            destinationItems.value = data.destinationItems;

            console.log('[Receipt Config] Suggested match:', data.suggestedMatch);
            console.log('[Receipt Config] Destination items count:', data.destinationItems?.length || 0);

            // Set default completion option based on suggested match
            if (data.suggestedMatch && data.suggestedMatch.confidence >= 70) {
                form.completion_option = 'merge_suggested';
                form.merge_with_item_id = data.suggestedMatch.id;
                console.log('[Receipt Config] Auto-selected: merge_suggested');
            } else {
                form.completion_option = 'create_new';
                form.merge_with_item_id = null;
                console.log('[Receipt Config] Auto-selected: create_new');
                // Pre-fill new item fields from source item
                if (data.sourceItem) {
                    form.new_item_name = data.sourceItem.name;
                    form.new_item_sku = data.sourceItem.sku || '';
                    form.new_item_price = data.sourceItem.price?.toString() || '';
                    form.new_item_notes = data.sourceItem.notes || '';
                }
            }
        } catch (error: any) {
            console.error('[Receipt Config] Failed to fetch suggested matches:', error);
            if (error.response) {
                console.error('[Receipt Config] Error status:', error.response.status);
                console.error('[Receipt Config] Error data:', error.response.data);
            }
        } finally {
            loadingMatches.value = false;
        }
    } else {
        // Reset matches if not incoming transfer
        console.log('[Receipt Config] Resetting matches (not incoming transfer or no item selected)');
        suggestedMatch.value = null;
        destinationItems.value = [];
    }
});

// =====================================================
// AUTO-SELECTION WATCHERS
// Auto-select dropdown options when only one option is available
// =====================================================

// Auto-select trusted partner when only one is available
watch([trustedPartnersForTransfer, () => form.use_pairing_code], ([locations, usePairingCode]) => {
    // Only auto-select for trusted location mode (not pairing code)
    if (usePairingCode) return;

    // Only auto-select if exactly one trusted partner and user hasn't already selected
    // Guard against undefined locations during loading
    if (locations?.length === 1 && !form.other_location_id) {
        form.other_location_id = String(locations[0].id);
    }
}, { immediate: true });

// Auto-select item when only one is available in searchableItems
watch(searchableItems, (items) => {
    // Only auto-select if exactly one item available and user hasn't already selected
    if (items.length === 1 && !currentItemId.value) {
        currentItemId.value = items[0].id;
    }
}, { immediate: true });

// Auto-set transfer type based on item's consumable property
// Durable items (consumable=false) default to loan, consumable items default to permanent
watch(currentItemId, (newItemId) => {
    if (!newItemId) return;

    const item = availableItems.value.find(i => i.id === Number(newItemId));
    if (item) {
        // consumable = true → permanent, consumable = false (durable) → loan
        currentTransferType.value = item.consumable === false ? 'loan' : 'permanent';
    }
});

// Auto-select merge_with_item_id when only one destination item is available (for manual merge)
watch([destinationItems, () => form.completion_option], ([items, completionOption]) => {
    // Only auto-select for merge_manual option
    if (completionOption !== 'merge_manual') return;

    // Only auto-select if exactly one destination item and user hasn't already selected
    if (items.length === 1 && !form.merge_with_item_id) {
        form.merge_with_item_id = items[0].id;
    }
}, { immediate: true });

// Auto-select initiating location when only one is available (for multi-location users)
watch([() => props.eligibleLocations, () => form.use_pairing_code, () => form.direction], ([locations, usePairingCode, direction]) => {
    // Only applies when location selector is shown and user hasn't selected
    if (!showLocationSelector.value) return;
    if (selectedLocationId.value) return;

    // For trusted location mode incoming transfers, or general cases with one eligible location
    if (!usePairingCode && locations.length === 1) {
        selectedLocationId.value = locations[0].id;
    }
}, { immediate: true });

// ============================================================================
// Draft Auto-Save Watchers
// ============================================================================

// Debounce helper function
let draftSaveTimeout: ReturnType<typeof setTimeout> | null = null;
const debouncedSaveDraft = () => {
    if (draftSaveTimeout) {
        clearTimeout(draftSaveTimeout);
    }
    draftSaveTimeout = setTimeout(() => {
        saveDraft();
    }, 500); // 500ms debounce delay
};

// Watch form fields for changes and auto-save
watch(
    () => ({
        direction: form.direction,
        use_pairing_code: form.use_pairing_code,
        other_location_id: form.other_location_id,
        notes: form.notes,
        charge_applied: form.charge_applied,
        selected_location_id: selectedLocationId.value,
    }),
    () => {
        // Only auto-save if not currently restoring and no pre-selection
        if (!isRestoringDraft.value && shouldRestoreDraft()) {
            debouncedSaveDraft();
        }
    },
    { deep: true }
);

// Watch selectedItems for changes and auto-save
watch(
    selectedItems,
    () => {
        // Only auto-save if not currently restoring and no pre-selection
        if (!isRestoringDraft.value && shouldRestoreDraft()) {
            debouncedSaveDraft();
        }
    },
    { deep: true }
);

// Watch pending item fields for changes and auto-save
watch(
    () => ({
        item_id: currentItemId.value,
        quantity: currentQuantity.value,
        transfer_type: currentTransferType.value,
        expected_return_at: currentExpectedReturnAt.value,
    }),
    () => {
        // Only auto-save if not currently restoring and no pre-selection
        if (!isRestoringDraft.value && shouldRestoreDraft()) {
            debouncedSaveDraft();
        }
    },
    { deep: true }
);

// ============================================================================
// Component Lifecycle - Draft Restoration
// ============================================================================

onMounted(() => {
    // Only attempt to restore draft if no pre-selection props are present
    if (shouldRestoreDraft()) {
        const draft = loadDraft();
        if (draft) {
            // Start Phase 1 of draft restoration (form metadata)
            // Phase 2 (items) will be completed by the availableItems watcher
            restoreDraft(draft);
        }
    }
});

// Handle completion option change
const handleCompletionOptionChange = (option: 'merge_suggested' | 'merge_manual' | 'create_new') => {
    form.completion_option = option;

    if (option === 'merge_suggested' && suggestedMatch.value) {
        form.merge_with_item_id = suggestedMatch.value.id;
    } else if (option === 'merge_manual') {
        form.merge_with_item_id = null;
    } else if (option === 'create_new') {
        form.merge_with_item_id = null;
        // Pre-fill new item fields from source item
        const sourceItem = availableItems.value.find(item => item.id === Number(form.item_id));
        if (sourceItem) {
            form.new_item_name = sourceItem.name;
            form.new_item_sku = sourceItem.sku || '';
            form.new_item_price = sourceItem.price?.toString() || '';
            form.new_item_notes = sourceItem.notes || '';
        }
    }
};

// Validate selected items against current source location
const validateSelectedItems = (): { hasChanges: boolean; removedItems: string[]; adjustedItems: string[] } => {
    const availableItemIds = new Set(availableItems.value.map(item => item.id));
    const removedItems: string[] = [];
    const adjustedItems: string[] = [];

    // Validate and update selectedItems
    selectedItems.value = selectedItems.value.filter(selected => {
        if (!availableItemIds.has(selected.item_id)) {
            removedItems.push(selected.item.name);
            return false;
        }

        // Update item reference and validate quantity
        const newItem = availableItems.value.find(item => item.id === selected.item_id)!;
        const maxQty = newItem.available_quantity ?? newItem.quantity_on_hand;

        if (selected.quantity > maxQty) {
            adjustedItems.push(`${selected.item.name} (reduced from ${selected.quantity} to ${maxQty})`);
            selected.quantity = maxQty;
        }

        selected.item = newItem;
        return true;
    });

    // Validate legacy item_id (for backward compatibility)
    if (form.item_id && !availableItemIds.has(Number(form.item_id))) {
        const oldItem = props.items.find(item => item.id === Number(form.item_id));
        if (oldItem && !props.preselectedItemId) {
            removedItems.push(oldItem.name);
            form.item_id = '';
        }
    }

    return {
        hasChanges: removedItems.length > 0 || adjustedItems.length > 0,
        removedItems,
        adjustedItems
    };
};

const submit = () => {
    // Auto-add item if user filled out the "Add an item" section but forgot to click "Add"
    const shouldAutoAdd = currentItemId.value &&
                          currentQuantity.value > 0 &&
                          !quantityError.value;

    if (shouldAutoAdd) {
        console.log('Auto-adding item before submission');
        addItem();
    }

    // Validate selected items before submission
    const validation = validateSelectedItems();
    if (validation.hasChanges) {
        // Check if all items were removed
        if (selectedItems.value.length === 0 && !form.item_id) {
            validationRemovedItems.value = validation.removedItems;
            validationAdjustedItems.value = [];
            showValidationModal.value = true;
            return; // Don't proceed with submission
        }

        // Store validation results and show modal
        validationRemovedItems.value = validation.removedItems;
        validationAdjustedItems.value = validation.adjustedItems;
        showValidationModal.value = true;
        return; // Don't submit yet, wait for user's confirmation
    }

    // Check if we need to prompt for charge preference
    if (shouldPromptForCharge.value) {
        showChargeModal.value = true;
        return; // Don't submit yet, wait for user's choice
    }

    // Set charge_applied based on sender's charge setting
    if (!form.use_pairing_code && (form.direction === 'outgoing' || form.direction === 'incoming') && senderChargeSetting.value) {
        if (senderChargeSetting.value === 'always') {
            form.charge_applied = true;
            // Show price confirmation for always-charge scenario
            if (selectedItemsTotal.value > 0) {
                priceOverrideValue.value = '';
                priceOverrideEnabled.value = false;
                showPriceConfirmModal.value = true;
                return; // Don't submit yet, wait for price confirmation
            }
        } else if (senderChargeSetting.value === 'never') {
            form.charge_applied = false;
        } else if (senderChargeSetting.value === 'ask') {
            // For outgoing transfers, charge_applied is already set by the modal
            // For incoming requests, set to false (sender will be prompted when they process the transfer)
            if (form.direction === 'incoming') {
                form.charge_applied = false;
            }
        }
    }

    submitForm();
};

const submitForm = () => {
    // Convert selectedItems to items[] array for multi-item support
    if (selectedItems.value.length > 0) {
        form.items = selectedItems.value.map(si => ({
            item_id: si.item_id,
            quantity: si.quantity,
            transfer_type: si.transfer_type,
            expected_return_at: si.expected_return_at || null,
        }));
        // Clear legacy single-item fields
        form.item_id = '';
        form.quantity = 0;
    }

    const formData = form.data();
    console.log('Submitting form with data:', formData);
    console.log('Items array:', formData.items);
    console.log('Legacy item_id:', formData.item_id);
    console.log('Charge applied:', formData.charge_applied);

    form.post(route('locations.transfers.store', props.location.id), {
        onError: (errors) => {
            console.error('Form submission errors:', errors);
            console.log('All errors:', form.errors);
        },
        onSuccess: () => {
            console.log('Form submitted successfully');

            // Clear cart from localStorage if this was a cart-based transfer
            if (props.preselectedCartItems && props.preselectedOtherLocationId) {
                const cartKey = `cart_${props.preselectedOtherLocationId}`;
                localStorage.removeItem(cartKey);
            }

            // Clear draft from localStorage
            clearDraft();
        },
    });
};

const handleChargeChoice = (applyCharge: boolean) => {
    form.charge_applied = applyCharge;
    showChargeModal.value = false;

    // If user chose to charge and there's a price, show price confirmation
    if (applyCharge && selectedItemsTotal.value > 0) {
        priceOverrideValue.value = '';
        priceOverrideEnabled.value = false;
        showPriceConfirmModal.value = true;
        return;
    }

    submitForm();
};

// Handle price confirmation
const handlePriceConfirm = () => {
    // Set the calculated amount
    form.calculated_charge_amount = selectedItemsTotal.value;

    // Check if user provided an override price
    if (priceOverrideEnabled.value && priceOverrideValue.value !== '') {
        const overrideAmount = parseFloat(priceOverrideValue.value);
        if (!isNaN(overrideAmount) && overrideAmount >= 0) {
            form.override_charge_amount = overrideAmount;
        }
    } else {
        form.override_charge_amount = null;
    }

    form.price_confirmed = true;
    showPriceConfirmModal.value = false;
    submitForm();
};

const handlePriceConfirmCancel = () => {
    showPriceConfirmModal.value = false;
    // Reset price confirmation state
    priceOverrideEnabled.value = false;
    priceOverrideValue.value = '';
};

// Handle validation modal actions
const handleValidationProceed = () => {
    showValidationModal.value = false;

    // Check if all items were removed - don't proceed
    if (selectedItems.value.length === 0 && !form.item_id) {
        return;
    }

    // Continue with submission flow
    if (shouldPromptForCharge.value) {
        showChargeModal.value = true;
    } else if (shouldShowPriceConfirmation.value) {
        priceOverrideValue.value = '';
        priceOverrideEnabled.value = false;
        showPriceConfirmModal.value = true;
    } else {
        submitForm();
    }
};

const handleValidationCancel = () => {
    showValidationModal.value = false;
    // User can manually adjust items
};
</script>

<template>
    <Head :title="`Create Transfer - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.transfers.index', location.id)" aria-label="Back to transfers" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Create Transfer</h2>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <!-- Draft Restored Notification -->
                        <div v-if="showDraftNotification" class="mb-6 rounded-md bg-blue-50 border border-blue-200 p-4">
                            <div class="flex items-start justify-between">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div class="ml-3">
                                        <h3 class="text-sm font-medium text-blue-800">Draft Restored</h3>
                                        <p class="mt-1 text-sm text-blue-700">Your previous work has been restored. You can continue where you left off or clear the form to start over.</p>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    @click="showDraftNotification = false"
                                    class="ml-4 text-blue-400 hover:text-blue-600"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <!-- Draft Save Indicator -->
                        <div v-if="showDraftSaveIndicator" class="mb-4 flex items-center gap-2 text-sm text-gray-600">
                            <svg class="h-4 w-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                            </svg>
                            <span>Draft saved</span>
                        </div>

                        <!-- Global Error Display -->
                        <div v-if="Object.keys(form.errors).length > 0" class="mb-6 rounded-md bg-red-50 border border-red-200 p-4">
                            <div class="flex">
                                <svg class="h-5 w-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <div class="ml-3">
                                    <h3 class="text-sm font-medium text-red-800">There were errors with your submission:</h3>
                                    <ul class="mt-2 text-sm text-red-700 list-disc list-inside">
                                        <li v-for="(error, field) in form.errors" :key="field">{{ error }}</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <form @submit.prevent="submit" class="space-y-6">
                            <!-- Direction Toggle -->
                            <div>
                                <InputLabel value="Transfer Direction *" />
                                <div class="mt-2 grid grid-cols-2 gap-4">
                                    <button
                                        type="button"
                                        @click="form.direction = 'incoming'"
                                        :class="[
                                            'flex items-center justify-center gap-2 p-4 rounded-lg border-2 transition-colors min-h-[80px]',
                                            form.direction === 'incoming'
                                                ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                                        </svg>
                                        <span class="font-medium">Request Items</span>
                                        <span class="text-sm text-gray-500">(from another location)</span>
                                    </button>
                                    <button
                                        type="button"
                                        @click="form.direction = 'outgoing'"
                                        :class="[
                                            'flex items-center justify-center gap-2 p-4 rounded-lg border-2 transition-colors min-h-[80px]',
                                            form.direction === 'outgoing'
                                                ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 10l7-7m0 0l7 7m-7-7v18" />
                                        </svg>
                                        <span class="font-medium">Send Items</span>
                                        <span class="text-sm text-gray-500">(to another location)</span>
                                    </button>
                                </div>
                                <InputError :message="form.errors.direction" class="mt-2" />
                            </div>

                            <!-- Transfer Mode Selection -->
                            <div>
                                <InputLabel value="Transfer Mode" />
                                <div class="mt-2 grid grid-cols-2 gap-4">
                                    <button
                                        type="button"
                                        @click="form.use_pairing_code = false"
                                        :class="[
                                            'flex flex-col items-center justify-center gap-1 p-4 rounded-lg border-2 transition-colors min-h-[100px]',
                                            !form.use_pairing_code
                                                ? 'border-green-500 bg-green-50 text-green-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                        :disabled="!hasTrustedPartnersForTransfer"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                        </svg>
                                        <span class="font-medium">Trusted Location</span>
                                        <span class="text-xs text-gray-500">Auto-approved transfer</span>
                                    </button>
                                    <button
                                        type="button"
                                        @click="form.use_pairing_code = true"
                                        :class="[
                                            'flex flex-col items-center justify-center gap-1 p-4 rounded-lg border-2 transition-colors min-h-[100px]',
                                            form.use_pairing_code
                                                ? 'border-amber-500 bg-amber-50 text-amber-700'
                                                : 'border-gray-200 hover:border-gray-300'
                                        ]"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
                                        </svg>
                                        <span class="font-medium">Use Pairing Code</span>
                                        <span class="text-xs text-gray-500">For new or untrusted locations</span>
                                    </button>
                                </div>
                                <p v-if="!hasTrustedPartnersForTransfer" class="mt-2 text-sm text-gray-500">
                                    No trusted locations available. Use pairing code to transfer with any location.
                                </p>
                            </div>

                            <!-- Initiating Location Selection (for multi-location users) -->
                            <div v-if="showLocationSelector">
                                <InputLabel for="selected_location_id" value="Initiating Location *" />
                                <select
                                    id="selected_location_id"
                                    v-model="selectedLocationId"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option :value="null">Select a location</option>
                                    <option v-for="loc in eligibleLocations" :key="loc.id" :value="loc.id">
                                        {{ loc.name }}
                                    </option>
                                </select>
                                <p class="mt-1 text-sm text-gray-500">
                                    Select which of your locations should initiate this transfer
                                </p>
                                <!-- Warning when no location is selected -->
                                <div v-if="!hasSelectedLocation" class="mt-2 p-3 bg-yellow-50 border border-yellow-200 rounded-md">
                                    <div class="flex">
                                        <svg class="h-5 w-5 text-yellow-400 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                        </svg>
                                        <p class="text-sm text-yellow-700">
                                            Please select an initiating location to continue
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Trusted Location Selection (when not using pairing code) -->
                            <div v-if="!form.use_pairing_code">
                                <InputLabel
                                    for="other_location_id"
                                    :value="form.direction === 'incoming' ? 'Request From *' : 'Send To *'"
                                />
                                <select
                                    id="other_location_id"
                                    v-model="form.other_location_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option value="">Select a trusted location</option>
                                    <option v-for="loc in trustedPartnersForTransfer" :key="loc.id" :value="loc.id">
                                        {{ loc.name }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.other_location_id" class="mt-2" />
                                <p class="mt-1 text-sm text-green-600">
                                    <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Transfers to trusted locations are auto-approved.
                                </p>
                                <!-- Charge Setting Indicator -->
                                <div v-if="senderChargeSetting && (form.direction === 'outgoing' || form.direction === 'incoming')" class="mt-2 text-sm">
                                    <p v-if="senderChargeSetting === 'always'" class="text-amber-700 bg-amber-50 border border-amber-200 rounded-md p-2">
                                        <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <span v-if="form.direction === 'outgoing'">You will charge <strong>{{ selectedTrustedLocation?.name }}</strong> for this transfer.</span>
                                        <span v-else><strong>{{ selectedTrustedLocation?.name }}</strong> will charge you when they send the items.</span>
                                    </p>
                                    <p v-else-if="senderChargeSetting === 'ask'" class="text-blue-700 bg-blue-50 border border-blue-200 rounded-md p-2">
                                        <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <span v-if="form.direction === 'outgoing'">You'll be asked whether to charge <strong>{{ selectedTrustedLocation?.name }}</strong> for this transfer.</span>
                                        <span v-else><strong>{{ selectedTrustedLocation?.name }}</strong> will decide whether to charge you when they send the items.</span>
                                    </p>
                                    <p v-else-if="senderChargeSetting === 'never'" class="text-gray-600 bg-gray-50 border border-gray-200 rounded-md p-2">
                                        <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 15.636 5.636m12.728 12.728L5.636 5.636" />
                                        </svg>
                                        <span v-if="form.direction === 'outgoing'">You will not charge <strong>{{ selectedTrustedLocation?.name }}</strong> for this transfer.</span>
                                        <span v-else><strong>{{ selectedTrustedLocation?.name }}</strong> will not charge you when they send the items.</span>
                                    </p>
                                    <!-- Running Total Display -->
                                    <div v-if="shouldShowRunningTotal" class="mt-2 p-3 bg-indigo-50 border border-indigo-200 rounded-md">
                                        <div class="flex items-center justify-between">
                                            <div class="flex items-center gap-2">
                                                <svg class="h-5 w-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                                </svg>
                                                <span class="text-sm font-medium text-indigo-900">Transfer Value:</span>
                                            </div>
                                            <span class="text-lg font-bold text-indigo-900">{{ formatCurrency(selectedItemsTotal) }}</span>
                                        </div>
                                        <p class="mt-1 text-xs text-indigo-700">
                                            Based on {{ selectedItems.length + (hasValidPendingItem ? 1 : 0) }} item(s) with pricing information
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Pairing Code Info (when using pairing code) -->
                            <div v-else class="rounded-md bg-amber-50 border border-amber-200 p-4">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div class="ml-3">
                                        <h3 class="text-sm font-medium text-amber-800">Pairing Code Transfer</h3>
                                        <div class="mt-2 text-sm text-amber-700">
                                            <p v-if="form.direction === 'outgoing'">
                                                A pairing code (link) will be generated when you create this transfer. Share it with the receiving location so they can join and approve. Receivers can configure how to receive the items (merge with existing or create new) before or during their approval. The transfer completes automatically once both sides approve.
                                            </p>
                                            <p v-else>
                                                A pairing code (link) will be generated when you create this request. Share it with the sending location so they can join to select the item and approve. Once the sender approves, you'll be able to configure how to receive the items and then approve. The transfer completes automatically once both sides approve.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Multi-Item Selection (only for outgoing or trusted incoming, and when location is selected) -->
                            <div v-if="hasSelectedLocation && (form.direction === 'outgoing' || (!form.use_pairing_code && form.other_location_id))">
                                <InputLabel value="Items to Transfer *" />

                                <!-- Selected Items List -->
                                <div v-if="selectedItems.length > 0" class="mt-2 mb-4 space-y-3">
                                    <div v-for="(selected, index) in selectedItems" :key="`${selected.item_id}-${index}`"
                                         class="p-3 bg-gray-50 rounded-lg border border-gray-200">
                                        <!-- Item Header with Name, SKU, and Remove Button -->
                                        <div class="flex items-start justify-between gap-3 mb-3">
                                            <div class="flex-1">
                                                <span class="font-medium text-gray-900">{{ selected.item.name }}</span>
                                                <span v-if="selected.item.sku" class="text-gray-500 text-sm"> ({{ selected.item.sku }})</span>
                                            </div>
                                            <button type="button" @click="removeItem(index)"
                                                    class="text-red-500 hover:text-red-700 p-1 flex-shrink-0">
                                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                            </button>
                                        </div>

                                        <!-- Controls: Quantity and Transfer Type -->
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                            <!-- Quantity Input -->
                                            <div>
                                                <label class="block text-xs font-medium text-gray-700 mb-1">Quantity</label>
                                                <input type="number" v-model.number="selected.quantity" min="1"
                                                       :max="selected.item.available_quantity ?? selected.item.quantity_on_hand"
                                                       class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                                                       @change="updateItemQuantity(index, selected.quantity)" />
                                            </div>

                                            <!-- Transfer Type Selector -->
                                            <div>
                                                <label class="block text-xs font-medium text-gray-700 mb-1">Transfer Type</label>
                                                <select v-model="selected.transfer_type"
                                                        @change="updateItemTransferType(index, selected.transfer_type)"
                                                        class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                    <option value="permanent">Permanent</option>
                                                    <option value="loan">Loan</option>
                                                </select>
                                            </div>
                                        </div>

                                        <!-- Expected Return Date (only for loans) -->
                                        <div v-if="selected.transfer_type === 'loan'" class="mt-3">
                                            <label class="block text-xs font-medium text-gray-700 mb-1">Expected Return Date</label>
                                            <input type="date" v-model="selected.expected_return_at"
                                                   class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" />
                                        </div>
                                    </div>
                                    <p class="text-sm text-gray-600">
                                        Total: {{ selectedItems.length }} item(s), {{ totalSelectedQuantity }} unit(s)
                                    </p>
                                </div>

                                <!-- Add Item Form -->
                                <div class="mt-2 p-4 border border-dashed border-gray-300 rounded-lg bg-gray-50">
                                    <p class="text-sm font-medium text-gray-700 mb-3">Add an item:</p>
                                    <div v-if="loadingItems" class="text-sm text-gray-500">
                                        Loading items...
                                    </div>
                                    <div v-else class="space-y-3">
                                        <div class="flex flex-col sm:flex-row gap-3">
                                            <div class="flex-1">
                                                <SearchableSelect
                                                    v-model="currentItemId"
                                                    :options="searchableItems"
                                                    placeholder="Select an item"
                                                    empty-message="No items available"
                                                />
                                            </div>
                                            <div class="w-full sm:w-24">
                                                <input type="number" v-model.number="currentQuantity" min="1"
                                                       :max="maxAvailableQuantity ?? undefined"
                                                       placeholder="Qty"
                                                       class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                                       :class="{ 'border-red-300': quantityError }" />
                                            </div>
                                        </div>
                                        <!-- Per-item transfer type -->
                                        <div class="flex flex-col sm:flex-row gap-3 items-end">
                                            <div class="flex-1">
                                                <label class="block text-xs text-gray-500 mb-1">Transfer Type</label>
                                                <select v-model="currentTransferType"
                                                        class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                    <option value="permanent">Permanent</option>
                                                    <option value="loan">Loan (Temporary)</option>
                                                </select>
                                            </div>
                                            <div v-if="currentTransferType === 'loan'" class="flex-1">
                                                <label class="block text-xs text-gray-500 mb-1">Expected Return Date (optional)</label>
                                                <input type="date" v-model="currentExpectedReturnAt"
                                                       :min="new Date().toISOString().split('T')[0]"
                                                       class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" />
                                            </div>
                                            <button type="button" @click="addItem"
                                                    :disabled="!currentItemId || !currentQuantity || !!quantityError"
                                                    class="inline-flex items-center justify-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed min-h-[44px] w-full sm:w-auto">
                                                <svg class="h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                                </svg>
                                                Add
                                            </button>
                                        </div>
                                    </div>
                                    <p v-if="currentItem && maxAvailableQuantity !== null" class="mt-2 text-sm text-gray-500">
                                        Available: {{ maxAvailableQuantity }} units
                                    </p>
                                    <InputError :message="quantityError" class="mt-2" />
                                </div>
                                <InputError :message="form.errors.items || form.errors.item_id" class="mt-2" />
                            </div>

                            <!-- Note for incoming pairing code transfers -->
                            <div v-if="form.use_pairing_code && form.direction === 'incoming'" class="rounded-md bg-blue-50 border border-blue-200 p-4">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div class="ml-3">
                                        <p class="text-sm text-blue-700">
                                            Sender will select items and quantities after joining with the pairing code. After the sender approves, you'll be able to configure how to receive the items and then approve.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Transfer-level transfer type (only for incoming pairing code transfers where sender sets items) -->
                            <div v-if="form.use_pairing_code && form.direction === 'incoming'">
                                <InputLabel for="transfer_type" value="Transfer Type *" />
                                <select
                                    id="transfer_type"
                                    v-model="form.transfer_type"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option value="permanent">Permanent</option>
                                    <option value="loan">Loan (Temporary)</option>
                                </select>
                                <p class="mt-1 text-sm text-gray-500">This will apply to all items the sender adds.</p>
                                <InputError :message="form.errors.transfer_type" class="mt-2" />
                            </div>

                            <div v-if="form.use_pairing_code && form.direction === 'incoming' && form.transfer_type === 'loan'">
                                <InputLabel for="expected_return_at" value="Expected Return Date" />
                                <TextInput
                                    id="expected_return_at"
                                    v-model="form.expected_return_at"
                                    type="date"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.expected_return_at" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="notes" value="Notes" />
                                <textarea
                                    id="notes"
                                    v-model="form.notes"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    rows="3"
                                ></textarea>
                                <InputError :message="form.errors.notes" class="mt-2" />
                            </div>

                            <!-- Receipt Configuration (for incoming transfers only) -->
                            <div v-if="form.direction === 'incoming' && form.item_id && !form.use_pairing_code" class="border-t pt-6">
                                <div class="mb-4">
                                    <h3 class="text-lg font-medium text-gray-900">How would you like to receive these items?</h3>
                                    <p class="mt-1 text-sm text-gray-600">
                                        Pre-configure how you want to handle the incoming items. The transfer will complete automatically after the sender approves.
                                    </p>
                                </div>

                                <div v-if="loadingMatches" class="text-center py-8">
                                    <div class="inline-block animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600"></div>
                                    <p class="mt-2 text-sm text-gray-600">Finding matching items...</p>
                                </div>

                                <div v-else class="space-y-4">
                                    <!-- Option 1: Merge with Suggested Match (if available) -->
                                    <div v-if="suggestedMatch"
                                         class="border rounded-lg p-4 cursor-pointer transition-all"
                                         :class="form.completion_option === 'merge_suggested'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'"
                                         @click="handleCompletionOptionChange('merge_suggested')">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="merge_suggested"
                                                :value="'merge_suggested'"
                                                v-model="form.completion_option"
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
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add quantity to existing item: <strong>{{ suggestedMatch.name }}</strong>
                                                    <span v-if="suggestedMatch.sku" class="text-gray-500">(SKU: {{ suggestedMatch.sku }})</span>
                                                </p>
                                                <p class="mt-1 text-xs text-gray-500">
                                                    Current quantity: {{ suggestedMatch.quantity_on_hand }} units
                                                </p>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 2: Merge with Manual Selection -->
                                    <div class="border rounded-lg p-4 transition-all"
                                         :class="form.completion_option === 'merge_manual'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="merge_manual"
                                                :value="'merge_manual'"
                                                v-model="form.completion_option"
                                                @change="handleCompletionOptionChange('merge_manual')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                                :disabled="destinationItems.length === 0"
                                            />
                                            <div class="flex-1">
                                                <label for="merge_manual" class="block font-medium cursor-pointer"
                                                       :class="destinationItems.length === 0 ? 'text-gray-400' : 'text-gray-900'"
                                                       @click="destinationItems.length > 0 && handleCompletionOptionChange('merge_manual')">
                                                    Merge with Different Existing Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Choose a different item to merge with
                                                </p>

                                                <!-- No items message -->
                                                <div v-if="destinationItems.length === 0" class="mt-2 text-sm text-amber-600">
                                                    No existing items at this location. You can only create a new item.
                                                </div>

                                                <!-- Manual item selection dropdown -->
                                                <div v-else-if="form.completion_option === 'merge_manual'" class="mt-3" @click.stop>
                                                    <SearchableSelect
                                                        v-model="form.merge_with_item_id"
                                                        :options="destinationItems"
                                                        placeholder="Search by name, SKU, or vendor item #..."
                                                        empty-message="No items available at this location"
                                                    />
                                                    <InputError :message="form.errors.merge_with_item_id" class="mt-2" />
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Option 3: Create New Item -->
                                    <div class="border rounded-lg p-4 transition-all"
                                         :class="form.completion_option === 'create_new'
                                             ? 'border-indigo-500 bg-indigo-50 ring-2 ring-indigo-500'
                                             : 'border-gray-300 hover:border-indigo-300'">
                                        <div class="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                id="create_new"
                                                :value="'create_new'"
                                                v-model="form.completion_option"
                                                @change="handleCompletionOptionChange('create_new')"
                                                class="mt-1 text-indigo-600 focus:ring-indigo-500"
                                            />
                                            <div class="flex-1">
                                                <label for="create_new" class="block font-medium text-gray-900 cursor-pointer" @click="handleCompletionOptionChange('create_new')">
                                                    Create as New Item
                                                </label>
                                                <p class="mt-1 text-sm text-gray-600">
                                                    Add this as a new item in your inventory
                                                </p>

                                                <!-- New item creation fields -->
                                                <div v-if="form.completion_option === 'create_new'" class="mt-4 space-y-3" @click.stop>
                                                    <div>
                                                        <InputLabel for="new_item_name" value="Item Name *" />
                                                        <TextInput
                                                            id="new_item_name"
                                                            v-model="form.new_item_name"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                            required
                                                        />
                                                        <InputError :message="form.errors.new_item_name" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_sku" value="SKU" />
                                                        <TextInput
                                                            id="new_item_sku"
                                                            v-model="form.new_item_sku"
                                                            type="text"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="form.errors.new_item_sku" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_price" value="Price" />
                                                        <TextInput
                                                            id="new_item_price"
                                                            v-model="form.new_item_price"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            class="mt-1 block w-full"
                                                        />
                                                        <InputError :message="form.errors.new_item_price" class="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel for="new_item_notes" value="Notes" />
                                                        <textarea
                                                            id="new_item_notes"
                                                            v-model="form.new_item_notes"
                                                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                            rows="2"
                                                        ></textarea>
                                                        <InputError :message="form.errors.new_item_notes" class="mt-2" />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-center justify-between gap-4">
                                <!-- Clear Form Button (only show if draft was restored or draft exists) -->
                                <SecondaryButton
                                    v-if="draftRestored || hasDraft"
                                    type="button"
                                    @click="clearDraft"
                                    class="min-h-[44px]"
                                >
                                    Clear Form
                                </SecondaryButton>
                                <div v-else></div>

                                <PrimaryButton :disabled="!hasSelectedLocation || form.processing || loadingItems || (form.direction === 'outgoing' && !hasItemsToTransfer && !form.use_pairing_code) || (!form.use_pairing_code && !!form.other_location_id && !hasItemsToTransfer)" class="min-h-[44px] w-full sm:w-auto justify-center">
                                    <template v-if="form.use_pairing_code">
                                        {{ form.direction === 'incoming' ? 'Create Request & Get Pairing Code' : 'Create Transfer & Get Pairing Code' }}
                                    </template>
                                    <template v-else>
                                        {{ form.direction === 'incoming' ? 'Request Transfer' : 'Send Transfer' }}
                                        <span v-if="selectedItems.length > 0" class="ml-1">({{ selectedItems.length }} items)</span>
                                    </template>
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- Validation Modal -->
        <Modal :show="showValidationModal" @close="handleValidationCancel" max-width="lg">
            <div class="p-6">
                <div class="flex items-start mb-4">
                    <div class="flex-shrink-0">
                        <svg class="h-6 w-6 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <div class="ml-3 flex-1">
                        <h2 class="text-lg font-medium text-gray-900">
                            {{ selectedItems.length === 0 && !form.item_id ? 'Cannot Proceed with Transfer' : 'Items Updated' }}
                        </h2>
                    </div>
                </div>

                <div class="mb-6 space-y-4">
                    <!-- All items removed - error state -->
                    <div v-if="selectedItems.length === 0 && !form.item_id" class="rounded-md bg-red-50 border border-red-200 p-4">
                        <p class="text-sm text-red-800 font-medium mb-2">
                            All selected items have been removed because they are no longer available from the source location.
                        </p>
                        <p class="text-sm text-red-700">
                            Please select different items or change your transfer configuration.
                        </p>
                        <div v-if="validationRemovedItems.length > 0" class="mt-3">
                            <p class="text-sm font-medium text-red-800 mb-1">Removed items:</p>
                            <ul class="list-disc list-inside text-sm text-red-700 space-y-1">
                                <li v-for="item in validationRemovedItems" :key="item">{{ item }}</li>
                            </ul>
                        </div>
                    </div>

                    <!-- Some items removed or adjusted -->
                    <div v-else>
                        <p class="text-sm text-gray-700 mb-4">
                            Some items in your transfer have been automatically updated to ensure they are available from the source location.
                        </p>

                        <!-- Removed items -->
                        <div v-if="validationRemovedItems.length > 0" class="rounded-md bg-amber-50 border border-amber-200 p-4 mb-3">
                            <p class="text-sm font-medium text-amber-900 mb-2">
                                <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                Items Removed ({{ validationRemovedItems.length }}):
                            </p>
                            <ul class="list-disc list-inside text-sm text-amber-800 space-y-1 ml-5">
                                <li v-for="item in validationRemovedItems" :key="item">{{ item }}</li>
                            </ul>
                            <p class="text-xs text-amber-700 mt-2">
                                These items are not available from the current source location.
                            </p>
                        </div>

                        <!-- Adjusted quantities -->
                        <div v-if="validationAdjustedItems.length > 0" class="rounded-md bg-blue-50 border border-blue-200 p-4">
                            <p class="text-sm font-medium text-blue-900 mb-2">
                                <svg class="inline-block h-4 w-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Quantities Adjusted ({{ validationAdjustedItems.length }}):
                            </p>
                            <ul class="list-disc list-inside text-sm text-blue-800 space-y-1 ml-5">
                                <li v-for="item in validationAdjustedItems" :key="item">{{ item }}</li>
                            </ul>
                            <p class="text-xs text-blue-700 mt-2">
                                Quantities reduced to match available stock at the source location.
                            </p>
                        </div>

                        <div class="mt-4 p-3 bg-gray-50 rounded-md border border-gray-200">
                            <p class="text-sm text-gray-700">
                                <strong>Remaining items:</strong> {{ selectedItems.length }} item(s) will be included in the transfer.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row justify-end gap-3">
                    <SecondaryButton @click="handleValidationCancel" class="min-h-[44px] justify-center">
                        {{ selectedItems.length === 0 && !form.item_id ? 'Close' : 'Cancel & Review' }}
                    </SecondaryButton>
                    <PrimaryButton
                        v-if="selectedItems.length > 0 || form.item_id"
                        @click="handleValidationProceed"
                        class="min-h-[44px] justify-center"
                    >
                        Proceed with {{ selectedItems.length }} Item(s)
                    </PrimaryButton>
                </div>
            </div>
        </Modal>

        <!-- Charge Preference Modal -->
        <Modal :show="showChargeModal" @close="showChargeModal = false" max-width="md">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Charge for Transfer?
                </h2>
                <p class="text-sm text-gray-600 mb-6">
                    Would you like to charge <strong>{{ selectedTrustedLocation?.name }}</strong> for this transfer?
                    This will add the transfer value to your trust relationship balance.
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

        <!-- Price Confirmation Modal -->
        <Modal :show="showPriceConfirmModal" @close="handlePriceConfirmCancel" max-width="lg">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900 mb-4">
                    Confirm Transfer Price
                </h2>

                <div class="space-y-4">
                    <!-- Items Summary (only permanent transfers are charged) -->
                    <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                        <h3 class="text-sm font-medium text-gray-700 mb-3">Permanent Transfers (Chargeable)</h3>
                        <div class="space-y-2">
                            <template v-for="item in selectedItems" :key="item.item_id">
                                <div v-if="item.transfer_type === 'permanent'" class="flex justify-between text-sm">
                                    <span class="text-gray-600">
                                        {{ item.item.name }} × {{ item.quantity }}
                                    </span>
                                    <span class="font-medium text-gray-900">
                                        {{ item.item.price ? formatCurrency(item.item.price * item.quantity) : '—' }}
                                    </span>
                                </div>
                            </template>
                            <div v-if="selectedItems.filter(i => i.transfer_type === 'permanent').length === 0" class="text-sm text-gray-500 italic">
                                No permanent transfers
                            </div>
                        </div>
                        <!-- Loan items note -->
                        <div v-if="selectedItems.some(i => i.transfer_type === 'loan')" class="mt-2 text-xs text-gray-500">
                            <span class="font-medium">Note:</span> Loan items ({{ selectedItems.filter(i => i.transfer_type === 'loan').length }}) are not included in the charge amount.
                        </div>
                        <div class="mt-3 pt-3 border-t border-gray-200 flex justify-between">
                            <span class="text-sm font-medium text-gray-700">Calculated Total:</span>
                            <span class="text-lg font-bold text-indigo-600">{{ formatCurrency(selectedItemsTotal) }}</span>
                        </div>
                    </div>

                    <!-- Price Override Option -->
                    <div class="bg-amber-50 rounded-lg p-4 border border-amber-200">
                        <div class="flex items-start gap-3">
                            <input
                                type="checkbox"
                                id="enable-price-override"
                                v-model="priceOverrideEnabled"
                                class="mt-1 h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                            />
                            <div class="flex-1">
                                <label for="enable-price-override" class="text-sm font-medium text-amber-800 cursor-pointer">
                                    Override the calculated price
                                </label>
                                <p class="text-xs text-amber-700 mt-1">
                                    You can adjust the charge amount if needed. The final price will be visible to {{ selectedTrustedLocation?.name }}.
                                </p>

                                <div v-if="priceOverrideEnabled" class="mt-3">
                                    <label for="override-price" class="block text-sm font-medium text-amber-800 mb-1">
                                        Custom Price
                                    </label>
                                    <div class="relative">
                                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-500">$</span>
                                        <input
                                            id="override-price"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            v-model="priceOverrideValue"
                                            :placeholder="selectedItemsTotal.toFixed(2)"
                                            class="w-full pl-7 pr-4 py-2 border border-amber-300 rounded-md focus:ring-amber-500 focus:border-amber-500"
                                        />
                                    </div>
                                    <div v-if="priceOverrideValue && parseFloat(priceOverrideValue) !== selectedItemsTotal" class="mt-2 text-sm">
                                        <span v-if="parseFloat(priceOverrideValue) > selectedItemsTotal" class="text-red-600">
                                            +{{ formatCurrency(parseFloat(priceOverrideValue) - selectedItemsTotal) }} more than calculated
                                        </span>
                                        <span v-else-if="parseFloat(priceOverrideValue) < selectedItemsTotal" class="text-green-600">
                                            {{ formatCurrency(selectedItemsTotal - parseFloat(priceOverrideValue)) }} less than calculated
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Final Summary -->
                    <div class="bg-indigo-50 rounded-lg p-4 border border-indigo-200">
                        <div class="flex justify-between items-center">
                            <span class="text-sm font-medium text-indigo-800">Final Charge Amount:</span>
                            <span class="text-xl font-bold text-indigo-900">
                                {{ priceOverrideEnabled && priceOverrideValue
                                    ? formatCurrency(parseFloat(priceOverrideValue) || 0)
                                    : formatCurrency(selectedItemsTotal)
                                }}
                            </span>
                        </div>
                        <p class="text-xs text-indigo-700 mt-2">
                            This amount will be charged to <strong>{{ selectedTrustedLocation?.name }}</strong> and added to your trust relationship balance.
                        </p>
                    </div>
                </div>

                <div class="mt-6 flex flex-col sm:flex-row justify-end gap-3">
                    <SecondaryButton @click="handlePriceConfirmCancel" class="min-h-[44px] justify-center">
                        Cancel
                    </SecondaryButton>
                    <PrimaryButton @click="handlePriceConfirm" class="min-h-[44px] justify-center">
                        Confirm & Create Transfer
                    </PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

