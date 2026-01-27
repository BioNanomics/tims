/**
 * Transfer Draft Utilities
 * Handles localStorage operations for transfer draft/auto-save functionality
 */

export interface DraftItem {
    item_id: number;
    quantity: number;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
}

export interface PendingItem {
    item_id: number | string | null;
    quantity: number;
    transfer_type: 'permanent' | 'loan';
    expected_return_at: string;
}

export interface DraftData {
    timestamp: number;
    selected_location_id: number | null;
    direction: 'incoming' | 'outgoing';
    use_pairing_code: boolean;
    other_location_id: number | null;
    selectedItems: DraftItem[];
    notes: string;
    charge_applied: boolean;
    pending_item: PendingItem | null;
}

export interface AvailableItem {
    id: number;
    available_quantity: number;
}

export interface ValidationResult {
    valid: DraftItem[];
    invalid: Array<{
        item: DraftItem;
        reason: string;
    }>;
}

const DRAFT_TTL = 24 * 60 * 60 * 1000; // 24 hours in milliseconds

/**
 * Get the draft storage key for a specific location and user
 */
export function getDraftStorageKey(locationId: number, userId: number): string {
    return `transfer_draft_${locationId}_${userId}`;
}

/**
 * Load draft from localStorage
 */
export function loadDraft(locationId: number, userId: number): DraftData | null {
    const key = getDraftStorageKey(locationId, userId);
    
    try {
        const stored = localStorage.getItem(key);
        if (!stored) return null;

        const draft: DraftData = JSON.parse(stored);
        
        // Check if draft has expired (older than 24 hours)
        if (isDraftExpired(draft.timestamp)) {
            localStorage.removeItem(key);
            return null;
        }

        return draft;
    } catch (error) {
        console.error('Failed to load draft:', error);
        return null;
    }
}

/**
 * Save draft to localStorage
 */
export function saveDraft(locationId: number, userId: number, draft: Omit<DraftData, 'timestamp'>): boolean {
    const key = getDraftStorageKey(locationId, userId);
    
    try {
        const draftData: DraftData = {
            ...draft,
            timestamp: Date.now(),
        };
        localStorage.setItem(key, JSON.stringify(draftData));
        return true;
    } catch (error) {
        console.error('Failed to save draft:', error);
        return false;
    }
}

/**
 * Clear draft from localStorage
 */
export function clearDraft(locationId: number, userId: number): boolean {
    const key = getDraftStorageKey(locationId, userId);
    
    try {
        localStorage.removeItem(key);
        return true;
    } catch (error) {
        console.error('Failed to clear draft:', error);
        return false;
    }
}

/**
 * Check if draft has expired
 */
export function isDraftExpired(timestamp: number): boolean {
    const age = Date.now() - timestamp;
    return age > DRAFT_TTL;
}

/**
 * Validate draft items against available inventory
 */
export function validateDraftItems(
    draftItems: DraftItem[],
    availableItems: AvailableItem[]
): ValidationResult {
    const valid: DraftItem[] = [];
    const invalid: Array<{ item: DraftItem; reason: string }> = [];

    for (const draftItem of draftItems) {
        const availableItem = availableItems.find(i => i.id === draftItem.item_id);
        
        if (!availableItem) {
            invalid.push({
                item: draftItem,
                reason: 'Item no longer exists at source location',
            });
        } else if (draftItem.quantity > availableItem.available_quantity) {
            invalid.push({
                item: draftItem,
                reason: `Only ${availableItem.available_quantity} available (requested ${draftItem.quantity})`,
            });
        } else {
            valid.push(draftItem);
        }
    }

    return { valid, invalid };
}

/**
 * Check if pending item has any data
 */
export function hasPendingItemData(pendingItem: PendingItem | null): boolean {
    if (!pendingItem) return false;
    return pendingItem.item_id !== null && pendingItem.item_id !== '';
}

