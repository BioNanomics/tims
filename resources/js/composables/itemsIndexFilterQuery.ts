import type { CustomFieldFilters } from '@/types';

export function pickActiveCustomFields(filters: CustomFieldFilters): CustomFieldFilters {
    const activeCustomFields: CustomFieldFilters = {};
    for (const [key, value] of Object.entries(filters)) {
        if (value !== '' && value !== null && value !== undefined) {
            if (typeof value === 'object' && !Array.isArray(value)) {
                const hasValue = Object.values(value).some(
                    v =>
                        v !== '' &&
                        v !== null &&
                        v !== undefined &&
                        (!Array.isArray(v) || v.length > 0),
                );
                if (hasValue) activeCustomFields[key] = value;
            } else {
                activeCustomFields[key] = value;
            }
        }
    }
    return activeCustomFields;
}

export type ItemsIndexFilterState = {
    searchQuery: string;
    lowStockOnly: boolean;
    /** When set, adds `low_available_stock` (location items index only). */
    lowAvailableStockOnly?: boolean;
    /** When set, adds `needs_review` (location items index only). */
    needsReviewOnly?: boolean;
    hideNoAvailable: boolean;
    inventoryAgeFilter?: string;
    consumableFilter: string;
    selectedCategoryIds: number[];
    selectedVendorIds: number[];
    selectedStorageLocationIds: number[];
    /** When set, adds `no_storage_location` (location items index only). */
    noStorageLocation?: boolean;
    customFieldFilters: CustomFieldFilters;
};

/**
 * Shared query shape for location items index and trusted inventory index.
 */
export function buildItemsIndexFilterQuery(state: ItemsIndexFilterState): Record<string, unknown> {
    const params: Record<string, unknown> = {};

    const trimmedSearch = state.searchQuery.trim();
    if (trimmedSearch) {
        params.search = trimmedSearch;
    }

    if (state.lowStockOnly) params.low_stock = true;
    if (state.lowAvailableStockOnly) params.low_available_stock = true;
    if (state.needsReviewOnly) params.needs_review = true;
    params.hide_no_available = state.hideNoAvailable;
    if (state.inventoryAgeFilter) params.inventory_age = state.inventoryAgeFilter;
    if (state.consumableFilter !== 'all') params.consumable = state.consumableFilter;
    if (state.selectedCategoryIds.length > 0) params.category_ids = state.selectedCategoryIds;
    if (state.selectedVendorIds.length > 0) params.vendor_ids = state.selectedVendorIds;
    if (state.selectedStorageLocationIds.length > 0) {
        params.storage_location_ids = state.selectedStorageLocationIds;
    }
    if (state.noStorageLocation) params.no_storage_location = true;

    const activeCustomFields = pickActiveCustomFields(state.customFieldFilters);
    if (Object.keys(activeCustomFields).length > 0) {
        params.custom_fields = activeCustomFields;
    }

    return params;
}
