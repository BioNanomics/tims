<script setup lang="ts">
import { ref, watch, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';

export interface ItemSuggestion {
    id: number;
    name: string;
    sku: string | null;
    quantity_on_hand: number;
    cost: number | null;
}

interface Props {
    modelValue: string;
    locationId: number;
    disabled?: boolean;
    placeholder?: string;
    minChars?: number;
}

interface Emits {
    (e: 'update:modelValue', value: string): void;
    (e: 'select', item: ItemSuggestion | null): void;
}

const props = withDefaults(defineProps<Props>(), {
    disabled: false,
    placeholder: 'Type to search items...',
    minChars: 2,
});

const emit = defineEmits<Emits>();

const inputRef = ref<HTMLInputElement | null>(null);
const dropdownRef = ref<HTMLDivElement | null>(null);
const showDropdown = ref(false);
const suggestions = ref<ItemSuggestion[]>([]);
const isLoading = ref(false);
const selectedIndex = ref(-1);
const dropdownStyle = ref<{ top: string; left: string; width: string }>({ top: '0px', left: '0px', width: '0px' });
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

// Handle input changes
const handleInput = (event: Event) => {
    const target = event.target as HTMLInputElement;
    const value = target.value;
    emit('update:modelValue', value);
    
    // Clear selection when user types
    emit('select', null);
    
    // Trigger search
    if (value.length >= props.minChars) {
        debouncedSearch(value);
    } else {
        suggestions.value = [];
        showDropdown.value = false;
    }
};

// Debounced search function
const debouncedSearch = (query: string) => {
    if (debounceTimer) clearTimeout(debounceTimer);
    
    debounceTimer = setTimeout(() => {
        performSearch(query);
    }, 300);
};

// Update dropdown position
const updateDropdownPosition = () => {
    if (!inputRef.value) return;

    const rect = inputRef.value.getBoundingClientRect();
    dropdownStyle.value = {
        top: `${rect.bottom}px`,
        left: `${rect.left}px`,
        width: `${rect.width}px`,
    };
};

// Perform the actual search
const performSearch = async (query: string) => {
    if (!query || query.length < props.minChars) {
        suggestions.value = [];
        showDropdown.value = false;
        return;
    }

    isLoading.value = true;
    try {
        const response = await axios.get(route('locations.items.search', props.locationId), {
            params: { query }
        });
        suggestions.value = response.data.results;
        showDropdown.value = suggestions.value.length > 0;
        selectedIndex.value = -1;

        // Update dropdown position after showing
        if (suggestions.value.length > 0) {
            await nextTick();
            updateDropdownPosition();
        }
    } catch (error) {
        console.error('Item search failed:', error);
        suggestions.value = [];
        showDropdown.value = false;
    } finally {
        isLoading.value = false;
    }
};

// Select an item from suggestions
const selectItem = (item: ItemSuggestion) => {
    emit('update:modelValue', item.name);
    emit('select', item);
    showDropdown.value = false;
    suggestions.value = [];
    selectedIndex.value = -1;
};

// Handle keyboard navigation
const handleKeydown = (event: KeyboardEvent) => {
    if (!showDropdown.value || suggestions.value.length === 0) return;
    
    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            selectedIndex.value = Math.min(selectedIndex.value + 1, suggestions.value.length - 1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            selectedIndex.value = Math.max(selectedIndex.value - 1, -1);
            break;
        case 'Enter':
            event.preventDefault();
            if (selectedIndex.value >= 0 && selectedIndex.value < suggestions.value.length) {
                selectItem(suggestions.value[selectedIndex.value]);
            }
            break;
        case 'Escape':
            showDropdown.value = false;
            selectedIndex.value = -1;
            break;
    }
};

// Close dropdown when clicking outside
const handleClickOutside = (event: MouseEvent) => {
    if (
        dropdownRef.value &&
        !dropdownRef.value.contains(event.target as Node) &&
        inputRef.value &&
        !inputRef.value.contains(event.target as Node)
    ) {
        showDropdown.value = false;
        selectedIndex.value = -1;
    }
};

onMounted(() => {
    document.addEventListener('click', handleClickOutside);
    window.addEventListener('scroll', updateDropdownPosition, true);
    window.addEventListener('resize', updateDropdownPosition);
});

onUnmounted(() => {
    document.removeEventListener('click', handleClickOutside);
    window.removeEventListener('scroll', updateDropdownPosition, true);
    window.removeEventListener('resize', updateDropdownPosition);
    if (debounceTimer) clearTimeout(debounceTimer);
});
</script>

<template>
    <div class="relative">
        <input
            ref="inputRef"
            type="text"
            :value="modelValue"
            @input="handleInput"
            @keydown="handleKeydown"
            :disabled="disabled"
            :placeholder="placeholder"
            class="border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm w-full"
            :class="{ 'bg-gray-100 cursor-not-allowed': disabled }"
        />

        <!-- Loading indicator -->
        <div v-if="isLoading" class="absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none">
            <svg class="animate-spin h-4 w-4 text-gray-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
        </div>
    </div>

    <!-- Dropdown suggestions - teleported to body to avoid overflow issues -->
    <Teleport to="body">
        <div
            v-if="showDropdown && suggestions.length > 0"
            ref="dropdownRef"
            :style="{
                position: 'fixed',
                top: dropdownStyle.top,
                left: dropdownStyle.left,
                width: dropdownStyle.width,
                zIndex: 9999
            }"
            class="bg-surface border border-gray-300 rounded-md shadow-lg max-h-60 overflow-y-auto mt-1"
        >
            <div
                v-for="(item, index) in suggestions"
                :key="item.id"
                @click="selectItem(item)"
                @mouseenter="selectedIndex = index"
                :class="[
                    'px-4 py-2 cursor-pointer',
                    index === selectedIndex ? 'bg-indigo-50 text-indigo-900' : 'text-gray-900 hover:bg-gray-50'
                ]"
            >
                <div class="flex items-center justify-between">
                    <div class="flex-1 min-w-0">
                        <div class="font-medium truncate">{{ item.name }}</div>
                        <div class="text-xs text-gray-500 flex items-center gap-2">
                            <span v-if="item.sku">SKU: {{ item.sku }}</span>
                            <span v-if="item.sku && item.quantity_on_hand !== null">•</span>
                            <span v-if="item.quantity_on_hand !== null">On hand: {{ item.quantity_on_hand }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>


