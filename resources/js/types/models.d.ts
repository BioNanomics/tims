/**
 * Shared domain shapes for Inertia pages and transfer flows.
 * Prefer importing from `@/types` instead of re-declaring per file.
 */

export interface Location {
    id: number;
    name: string;
}

/** Minimal user reference (e.g. transfer audit fields). Distinct from full `User` in index.d.ts. */
export interface NamedUser {
    id: number;
    name: string;
}

export type ChargeSetting = 'always' | 'ask' | 'never';

/** Vendor row in filter dropdowns / lists (may include item pivot when embedded on an item). */
export interface VendorSummary {
    id: number;
    name: string;
    is_global?: boolean;
    pivot?: VendorItemPivot;
}

export interface VendorItemPivot {
    item_id?: number;
    vendor_id?: number;
    item_number: string | null;
    vendor_sku: string | null;
    product_link?: string | null;
    preference?: 'preferred' | 'discouraged' | string | null;
}

// --- Transfer (Show page) ---

export interface TransferItemSourceSnapshot {
    id: number;
    name: string;
    sku: string | null;
    price: number | null;
    notes?: string | null;
}

export interface TransferItemDestinationSnapshot {
    id: number;
    name: string;
    sku: string | null;
}

export interface TransferItem {
    id: number;
    quantity: number;
    quantity_approved?: number | null;
    /** Unit price saved when the charge amount was calculated (decimal string); null if none. */
    charged_unit_price?: string | null;
    source_item: TransferItemSourceSnapshot | null;
    destination_item: TransferItemDestinationSnapshot | null;
    source_item_name: string | null;
    destination_item_name: string | null;
    merged: boolean;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string | null;
    actual_return_at?: string | null;
}

export interface Transfer {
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
    requested_by: NamedUser;
    approved_by: NamedUser | null;
    created_at: string;
    is_trusted_transfer: boolean;
    join_token: string | null;
    join_token_expires_at: string | null;
    join_url: string | null;
    sender_approved_at: string | null;
    sender_approved_by: NamedUser | null;
    receiver_approved_at: string | null;
    receiver_approved_by: NamedUser | null;
    completed_at: string | null;
    charge_applied: boolean;
    charge_amount: number | null;
    calculated_charge_amount: number | null;
    override_charge_amount: number | null;
    price_overridden: boolean;
    price_overridden_at: string | null;
    price_override_approved: boolean | null;
    price_override_approved_at: string | null;
    awaiting_price_override_approval: boolean;
    completion_option: string | null;
    merge_with_item_id: number | null;
    destination_storage_location_id?: number | null;
    new_item_name: string | null;
    new_item_sku: string | null;
    new_item_price: string | null;
    new_item_notes: string | null;
    receipt_configured_at: string | null;
    transfer_items: TransferItem[];
}

/** Destination inventory row for merge dropdowns on transfer completion. */
export interface TransferDestinationItem {
    id: number;
    name: string;
    sku: string;
    quantity_on_hand: number;
    price?: number | null;
    vendor_item_numbers?: string[];
    /** Set for items tracked per storage location: where merged stock can go. */
    storage_location_choices?: import('@/Utils/receiptStorageLocation').StorageLocationChoice[];
    default_storage_location_id?: number | null;
}

export interface SuggestedMatch extends TransferDestinationItem {
    confidence: number;
}

export interface TransferItemData {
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
    destination_storage_location_id?: number | null;
    new_item_name: string | null;
    new_item_sku: string | null;
    new_item_price: number | null;
    new_item_notes: string | null;
    receipt_configured_at: string | null;
    suggested_match: SuggestedMatch | null;
}

export interface TransferReceiptItemFormState {
    transfer_item_id: number;
    completion_option: 'merge_suggested' | 'merge_manual' | 'create_new';
    merge_with_item_id: number | null;
    destination_storage_location_id: number | null;
    new_item_name: string;
    new_item_sku: string;
    new_item_price: string | number | null;
    new_item_notes: string;
}

// --- Transfer (Create page) ---

export interface TrustedLocation extends Location {
    charge_setting: ChargeSetting;
    current_location_charge_setting: ChargeSetting;
}

export interface TransferCreateItem {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    available_quantity?: number;
    checked_out_quantity?: number;
    price?: number | null;
    notes?: string | null;
    consumable?: boolean;
    vendors?: TransferCreateItemVendor[];
    vendor_item_numbers?: string[];
    /** For items tracked per storage location: where outgoing stock can be taken from. */
    source_storage_location_choices?: import('@/Utils/receiptStorageLocation').StorageLocationChoice[];
}

export interface TransferCreateItemVendor {
    id: number;
    name: string;
    pivot: VendorItemPivot;
}

export interface TransferSelectedLine {
    item_id: number;
    quantity: number;
    item: TransferCreateItem;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
    /** Where the stock is taken from (items tracked per storage location) */
    source_storage_location_id?: number | null;
}

/** An outgoing line the sender can choose a storage location for when approving */
export interface TransferSourceStorageLine {
    id: number;
    item_name: string;
    quantity: number;
    /** False for loans, which come from one location */
    can_split: boolean;
    source_storage_location_id: number | null;
    choices: import('@/Utils/receiptStorageLocation').StorageLocationChoice[];
}

export interface TransferDraftPendingItem {
    item_id: number | string | null;
    quantity: number;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
    source_storage_location_id?: number | null;
}

export interface TransferDraftData {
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
        source_storage_location_id?: number | null;
    }[];
    notes: string;
    charge_applied: boolean;
    pending_item: TransferDraftPendingItem | null;
}

export interface EligibleLocation {
    id: number;
    name: string;
}

// --- Items index / trusted inventory filters ---

export interface ItemCategory {
    id: number;
    name: string;
}

export interface StorageLocationRow {
    id: number;
    name: string;
    path: string;
}

export interface StorageLocationNode {
    id: number;
    name: string;
    path: string;
    depth: number;
    children?: StorageLocationNode[];
}

export interface NumberValueInfo {
    decimal: number;
    display: string;
    representations: string[];
}

export interface CustomFieldDefinition {
    name: string;
    type: 'text' | 'number' | 'date' | 'boolean' | 'select' | 'multiselect';
    required: boolean;
    options?: string[];
    filtered_options?: string[];
    filtered_text_values?: string[];
    sort_order?: number;
    unique_values?: NumberValueInfo[];
}

export interface CustomFieldFilters {
    [key: string]: string | boolean | { min?: string; max?: string; values?: string[] };
}

export interface PaginatedItems<T> {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
}

export interface CategoryBasic {
    id: number;
    name: string;
    parent_id: number | null;
}
