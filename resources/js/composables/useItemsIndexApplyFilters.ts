import { router } from '@inertiajs/vue3';
import { nextTick, type Ref } from 'vue';

const DEFAULT_ONLY = [
    'items',
    'filters',
    'filteredCount',
    'categories',
    'vendors',
    'storageLocations',
    'customFieldDefinitions',
] as const;

/**
 * Debounced Inertia GET used by items index pages; restores search focus after navigation.
 */
export function useItemsIndexApplyFilters(options: {
    searchInputRef: Ref<HTMLInputElement | null>;
    getRequest: () => { url: string; params: Record<string, unknown> };
    /** Extra keys to merge on `only` (e.g. trusted inventory cart props). */
    onlyExtra?: string[];
}) {
    let debounceTimer: ReturnType<typeof setTimeout> | null = null;

    const applyFilters = (immediate = false) => {
        if (debounceTimer) clearTimeout(debounceTimer);

        const doApply = () => {
            const wasSearchFocused = document.activeElement === options.searchInputRef.value;
            const { url, params } = options.getRequest();
            const only = [...DEFAULT_ONLY, ...(options.onlyExtra ?? [])];

            // Inertia RequestPayload is stricter than our query object; params match prior page behavior.
            router.get(url, params as Parameters<typeof router.get>[1], {
                preserveScroll: true,
                preserveState: true,
                replace: true,
                only,
                onFinish: () => {
                    if (wasSearchFocused) {
                        nextTick(() => {
                            options.searchInputRef.value?.focus();
                        });
                    }
                },
            });
        };

        if (immediate) {
            doApply();
        } else {
            debounceTimer = setTimeout(doApply, 500);
        }
    };

    return { applyFilters };
}
