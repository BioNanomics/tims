<script setup lang="ts">
export type PreferenceValue = 'preferred' | 'discouraged' | '';

const props = defineProps<{
    modelValue: PreferenceValue;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: PreferenceValue): void;
}>();

const togglePreference = (value: 'preferred' | 'discouraged') => {
    // If already selected, deselect (set to empty). Otherwise, select.
    emit('update:modelValue', props.modelValue === value ? '' : value);
};
</script>

<template>
    <div class="inline-flex rounded-md shadow-sm" role="group">
        <!-- Preferred Button -->
        <button
            type="button"
            @click="togglePreference('preferred')"
            class="inline-flex items-center justify-center p-2 text-sm font-medium border rounded-l-md transition-colors focus:z-10 focus:ring-2 focus:ring-indigo-500 focus:outline-none"
            :class="modelValue === 'preferred'
                ? 'bg-amber-100 border-amber-400 hover:bg-amber-200'
                : 'bg-surface border-gray-300 hover:bg-gray-50'"
            :aria-pressed="modelValue === 'preferred'"
            :aria-label="modelValue === 'preferred' ? 'Preferred (click to remove)' : 'Mark as preferred vendor'"
            title="Preferred vendor"
        >
            <!-- Star icon -->
            <svg class="h-5 w-5" :class="modelValue === 'preferred' ? 'text-amber-500' : 'text-gray-400'" fill="currentColor" viewBox="0 0 20 20">
                <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
            </svg>
        </button>

        <!-- Discouraged Button -->
        <button
            type="button"
            @click="togglePreference('discouraged')"
            class="inline-flex items-center justify-center p-2 text-sm font-medium border rounded-r-md transition-colors focus:z-10 focus:ring-2 focus:ring-indigo-500 focus:outline-none -ml-px"
            :class="modelValue === 'discouraged'
                ? 'bg-red-100 border-red-400 hover:bg-red-200'
                : 'bg-surface border-gray-300 hover:bg-gray-50'"
            :aria-pressed="modelValue === 'discouraged'"
            :aria-label="modelValue === 'discouraged' ? 'Discouraged (click to remove)' : 'Mark as discouraged vendor'"
            title="Discouraged vendor"
        >
            <!-- Warning/Caution icon -->
            <svg class="h-5 w-5" :class="modelValue === 'discouraged' ? 'text-red-500' : 'text-gray-400'" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
            </svg>
        </button>
    </div>
</template>

