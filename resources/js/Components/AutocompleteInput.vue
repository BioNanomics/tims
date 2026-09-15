<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';

const props = defineProps<{
    modelValue: string;
    suggestions: string[];
    placeholder?: string;
    disabled?: boolean;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: string): void;
}>();

const inputRef = ref<HTMLInputElement | null>(null);
const showSuggestions = ref(false);
const selectedIndex = ref(-1);

// Filter suggestions based on current input
const filteredSuggestions = computed(() => {
    if (!props.modelValue || props.modelValue.trim() === '') {
        // Show all suggestions when input is empty
        return props.suggestions.slice(0, 10); // Limit to 10 for performance
    }
    
    const searchTerm = props.modelValue.toLowerCase();
    return props.suggestions
        .filter(s => s.toLowerCase().includes(searchTerm))
        .slice(0, 10); // Limit to 10 matches
});

const hasSuggestions = computed(() => filteredSuggestions.value.length > 0);

// Handle input change
const handleInput = (event: Event) => {
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', target.value);
    showSuggestions.value = true;
    selectedIndex.value = -1;
};

// Handle focus
const handleFocus = () => {
    if (hasSuggestions.value) {
        showSuggestions.value = true;
    }
};

// Handle blur (with delay to allow click on suggestion)
const handleBlur = () => {
    setTimeout(() => {
        showSuggestions.value = false;
        selectedIndex.value = -1;
    }, 200);
};

// Select a suggestion
const selectSuggestion = (suggestion: string) => {
    emit('update:modelValue', suggestion);
    showSuggestions.value = false;
    selectedIndex.value = -1;
    inputRef.value?.focus();
};

// Handle keyboard navigation
const handleKeydown = (event: KeyboardEvent) => {
    if (!showSuggestions.value || !hasSuggestions.value) return;

    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            selectedIndex.value = Math.min(selectedIndex.value + 1, filteredSuggestions.value.length - 1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            selectedIndex.value = Math.max(selectedIndex.value - 1, -1);
            break;
        case 'Enter':
            event.preventDefault();
            if (selectedIndex.value >= 0) {
                selectSuggestion(filteredSuggestions.value[selectedIndex.value]);
            }
            break;
        case 'Escape':
            showSuggestions.value = false;
            selectedIndex.value = -1;
            break;
    }
};

// Click outside handler
const handleClickOutside = (event: MouseEvent) => {
    const target = event.target as HTMLElement;
    if (inputRef.value && !inputRef.value.contains(target)) {
        showSuggestions.value = false;
    }
};

onMounted(() => {
    document.addEventListener('click', handleClickOutside);
});

onUnmounted(() => {
    document.removeEventListener('click', handleClickOutside);
});
</script>

<template>
    <div class="relative">
        <input
            ref="inputRef"
            type="text"
            :value="modelValue"
            @input="handleInput"
            @focus="handleFocus"
            @blur="handleBlur"
            @keydown="handleKeydown"
            :placeholder="placeholder"
            :disabled="disabled"
            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        
        <!-- Suggestions dropdown -->
        <div
            v-if="showSuggestions && hasSuggestions"
            class="absolute z-10 mt-1 w-full bg-surface border border-gray-300 rounded-md shadow-lg max-h-60 overflow-y-auto"
        >
            <div
                v-for="(suggestion, index) in filteredSuggestions"
                :key="suggestion"
                @mousedown.prevent="selectSuggestion(suggestion)"
                class="px-3 py-2 cursor-pointer text-sm hover:bg-indigo-50 transition-colors"
                :class="{
                    'bg-indigo-100': index === selectedIndex,
                    'text-gray-700': index !== selectedIndex,
                    'text-indigo-900': index === selectedIndex
                }"
            >
                {{ suggestion }}
            </div>
        </div>
        
        <!-- Hint text when there are suggestions available -->
        <div v-if="suggestions.length > 0 && !showSuggestions" class="mt-1 text-xs text-gray-500">
            {{ suggestions.length }} value{{ suggestions.length !== 1 ? 's' : '' }} available
        </div>
    </div>
</template>

