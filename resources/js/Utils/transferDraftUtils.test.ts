import { describe, it, expect, beforeEach, vi } from 'vitest';
import {
    getDraftStorageKey,
    loadDraft,
    saveDraft,
    clearDraft,
    isDraftExpired,
    validateDraftItems,
    hasPendingItemData,
    type DraftData,
    type DraftItem,
    type PendingItem,
    type AvailableItem,
} from './transferDraftUtils';

describe('transferDraftUtils', () => {
    const locationId = 1;
    const userId = 100;
    const storageKey = 'transfer_draft_1_100';

    beforeEach(() => {
        // Clear localStorage before each test
        localStorage.clear();
        vi.clearAllMocks();
    });

    describe('getDraftStorageKey', () => {
        it('should generate correct storage key', () => {
            expect(getDraftStorageKey(1, 100)).toBe('transfer_draft_1_100');
            expect(getDraftStorageKey(5, 42)).toBe('transfer_draft_5_42');
        });
    });

    describe('loadDraft', () => {
        it('should return null when no draft exists', () => {
            const draft = loadDraft(locationId, userId);
            expect(draft).toBeNull();
        });

        it('should load valid draft from localStorage', () => {
            const draftData: DraftData = {
                timestamp: Date.now(),
                selected_location_id: 1,
                direction: 'outgoing',
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [
                    { item_id: 1, quantity: 5, transfer_type: 'permanent', expected_return_at: '' },
                ],
                notes: 'Test notes',
                charge_applied: false,
                pending_item: null,
            };
            localStorage.setItem(storageKey, JSON.stringify(draftData));

            const draft = loadDraft(locationId, userId);
            expect(draft).toEqual(draftData);
        });

        it('should return null and clear storage for expired draft', () => {
            const expiredTimestamp = Date.now() - (25 * 60 * 60 * 1000); // 25 hours ago
            const draftData: DraftData = {
                timestamp: expiredTimestamp,
                selected_location_id: 1,
                direction: 'outgoing',
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [],
                notes: '',
                charge_applied: false,
                pending_item: null,
            };
            localStorage.setItem(storageKey, JSON.stringify(draftData));

            const draft = loadDraft(locationId, userId);
            expect(draft).toBeNull();
            expect(localStorage.getItem(storageKey)).toBeNull();
        });

        it('should handle corrupted data gracefully', () => {
            localStorage.setItem(storageKey, 'invalid json');
            const draft = loadDraft(locationId, userId);
            expect(draft).toBeNull();
        });

        it('should load draft with pending item', () => {
            const pendingItem: PendingItem = {
                item_id: 5,
                quantity: 3,
                transfer_type: 'loan',
                expected_return_at: '2024-12-31',
            };
            const draftData: DraftData = {
                timestamp: Date.now(),
                selected_location_id: 1,
                direction: 'outgoing',
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [],
                notes: '',
                charge_applied: false,
                pending_item: pendingItem,
            };
            localStorage.setItem(storageKey, JSON.stringify(draftData));

            const draft = loadDraft(locationId, userId);
            expect(draft?.pending_item).toEqual(pendingItem);
        });
    });

    describe('saveDraft', () => {
        it('should save draft to localStorage', () => {
            const draftData = {
                selected_location_id: 1,
                direction: 'outgoing' as const,
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [
                    { item_id: 1, quantity: 5, transfer_type: 'permanent' as const, expected_return_at: '' },
                ],
                notes: 'Test notes',
                charge_applied: false,
                pending_item: null,
            };

            const result = saveDraft(locationId, userId, draftData);
            expect(result).toBe(true);

            const stored = localStorage.getItem(storageKey);
            expect(stored).not.toBeNull();
            
            const savedDraft: DraftData = JSON.parse(stored!);
            expect(savedDraft.selected_location_id).toBe(1);
            expect(savedDraft.selectedItems).toHaveLength(1);
            expect(savedDraft.timestamp).toBeGreaterThan(0);
        });

        it('should save draft with multiple items', () => {
            const draftData = {
                selected_location_id: 1,
                direction: 'outgoing' as const,
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [
                    { item_id: 1, quantity: 5, transfer_type: 'permanent' as const, expected_return_at: '' },
                    { item_id: 2, quantity: 3, transfer_type: 'loan' as const, expected_return_at: '2024-12-31' },
                    { item_id: 3, quantity: 10, transfer_type: 'permanent' as const, expected_return_at: '' },
                ],
                notes: '',
                charge_applied: false,
                pending_item: null,
            };

            saveDraft(locationId, userId, draftData);

            const stored = localStorage.getItem(storageKey);
            const savedDraft: DraftData = JSON.parse(stored!);
            expect(savedDraft.selectedItems).toHaveLength(3);
        });

        it('should save draft with pending item', () => {
            const pendingItem: PendingItem = {
                item_id: 5,
                quantity: 3,
                transfer_type: 'loan',
                expected_return_at: '2024-12-31',
            };
            const draftData = {
                selected_location_id: 1,
                direction: 'outgoing' as const,
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [],
                notes: '',
                charge_applied: false,
                pending_item: pendingItem,
            };

            saveDraft(locationId, userId, draftData);

            const stored = localStorage.getItem(storageKey);
            const savedDraft: DraftData = JSON.parse(stored!);
            expect(savedDraft.pending_item).toEqual(pendingItem);
        });
    });

    describe('clearDraft', () => {
        it('should remove draft from localStorage', () => {
            const draftData = {
                selected_location_id: 1,
                direction: 'outgoing' as const,
                use_pairing_code: false,
                other_location_id: 2,
                selectedItems: [],
                notes: '',
                charge_applied: false,
                pending_item: null,
            };
            saveDraft(locationId, userId, draftData);
            expect(localStorage.getItem(storageKey)).not.toBeNull();

            const result = clearDraft(locationId, userId);
            expect(result).toBe(true);
            expect(localStorage.getItem(storageKey)).toBeNull();
        });

        it('should succeed even if draft does not exist', () => {
            const result = clearDraft(locationId, userId);
            expect(result).toBe(true);
        });
    });

    describe('isDraftExpired', () => {
        it('should return false for recent timestamp', () => {
            const timestamp = Date.now();
            expect(isDraftExpired(timestamp)).toBe(false);
        });

        it('should return false for timestamp within 24 hours', () => {
            const timestamp = Date.now() - (23 * 60 * 60 * 1000); // 23 hours ago
            expect(isDraftExpired(timestamp)).toBe(false);
        });

        it('should return true for timestamp older than 24 hours', () => {
            const timestamp = Date.now() - (25 * 60 * 60 * 1000); // 25 hours ago
            expect(isDraftExpired(timestamp)).toBe(true);
        });

        it('should return true for very old timestamp', () => {
            const timestamp = Date.now() - (7 * 24 * 60 * 60 * 1000); // 7 days ago
            expect(isDraftExpired(timestamp)).toBe(true);
        });
    });

    describe('validateDraftItems', () => {
        const availableItems: AvailableItem[] = [
            { id: 1, available_quantity: 10 },
            { id: 2, available_quantity: 5 },
            { id: 3, available_quantity: 20 },
        ];

        it('should validate all items when quantities are available', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 5, transfer_type: 'permanent', expected_return_at: '' },
                { item_id: 2, quantity: 3, transfer_type: 'loan', expected_return_at: '2024-12-31' },
            ];

            const result = validateDraftItems(draftItems, availableItems);
            expect(result.valid).toHaveLength(2);
            expect(result.invalid).toHaveLength(0);
        });

        it('should invalidate items that no longer exist', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 5, transfer_type: 'permanent', expected_return_at: '' },
                { item_id: 999, quantity: 3, transfer_type: 'permanent', expected_return_at: '' },
            ];

            const result = validateDraftItems(draftItems, availableItems);
            expect(result.valid).toHaveLength(1);
            expect(result.invalid).toHaveLength(1);
            expect(result.invalid[0].item.item_id).toBe(999);
            expect(result.invalid[0].reason).toContain('no longer exists');
        });

        it('should invalidate items with insufficient quantity', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 15, transfer_type: 'permanent', expected_return_at: '' }, // Only 10 available
                { item_id: 2, quantity: 3, transfer_type: 'permanent', expected_return_at: '' }, // OK
            ];

            const result = validateDraftItems(draftItems, availableItems);
            expect(result.valid).toHaveLength(1);
            expect(result.valid[0].item_id).toBe(2);
            expect(result.invalid).toHaveLength(1);
            expect(result.invalid[0].item.item_id).toBe(1);
            expect(result.invalid[0].reason).toContain('Only 10 available');
        });

        it('should handle empty draft items', () => {
            const result = validateDraftItems([], availableItems);
            expect(result.valid).toHaveLength(0);
            expect(result.invalid).toHaveLength(0);
        });

        it('should handle empty available items', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 5, transfer_type: 'permanent', expected_return_at: '' },
            ];

            const result = validateDraftItems(draftItems, []);
            expect(result.valid).toHaveLength(0);
            expect(result.invalid).toHaveLength(1);
            expect(result.invalid[0].reason).toContain('no longer exists');
        });

        it('should validate items at exact available quantity', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 10, transfer_type: 'permanent', expected_return_at: '' }, // Exactly 10 available
            ];

            const result = validateDraftItems(draftItems, availableItems);
            expect(result.valid).toHaveLength(1);
            expect(result.invalid).toHaveLength(0);
        });

        it('should handle mixed valid and invalid items', () => {
            const draftItems: DraftItem[] = [
                { item_id: 1, quantity: 5, transfer_type: 'permanent', expected_return_at: '' }, // Valid
                { item_id: 2, quantity: 10, transfer_type: 'permanent', expected_return_at: '' }, // Invalid - only 5 available
                { item_id: 3, quantity: 15, transfer_type: 'permanent', expected_return_at: '' }, // Valid
                { item_id: 999, quantity: 1, transfer_type: 'permanent', expected_return_at: '' }, // Invalid - doesn't exist
            ];

            const result = validateDraftItems(draftItems, availableItems);
            expect(result.valid).toHaveLength(2);
            expect(result.invalid).toHaveLength(2);
        });
    });

    describe('hasPendingItemData', () => {
        it('should return false for null pending item', () => {
            expect(hasPendingItemData(null)).toBe(false);
        });

        it('should return false for pending item with null item_id', () => {
            const pendingItem: PendingItem = {
                item_id: null,
                quantity: 1,
                transfer_type: 'permanent',
                expected_return_at: '',
            };
            expect(hasPendingItemData(pendingItem)).toBe(false);
        });

        it('should return false for pending item with empty string item_id', () => {
            const pendingItem: PendingItem = {
                item_id: '',
                quantity: 1,
                transfer_type: 'permanent',
                expected_return_at: '',
            };
            expect(hasPendingItemData(pendingItem)).toBe(false);
        });

        it('should return true for pending item with numeric item_id', () => {
            const pendingItem: PendingItem = {
                item_id: 5,
                quantity: 1,
                transfer_type: 'permanent',
                expected_return_at: '',
            };
            expect(hasPendingItemData(pendingItem)).toBe(true);
        });

        it('should return true for pending item with string item_id', () => {
            const pendingItem: PendingItem = {
                item_id: '5',
                quantity: 1,
                transfer_type: 'permanent',
                expected_return_at: '',
            };
            expect(hasPendingItemData(pendingItem)).toBe(true);
        });
    });
});

