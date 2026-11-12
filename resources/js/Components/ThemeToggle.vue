<script setup lang="ts">
import { useTheme } from '@/composables/useTheme';
import type { Theme } from '@/types';

withDefaults(
    defineProps<{
        compact?: boolean;
    }>(),
    {
        compact: false,
    },
);

const { preference, saveError, setTheme } = useTheme();

const options: { value: Theme; label: string }[] = [
    { value: 'light', label: 'Light' },
    { value: 'dark', label: 'Dark' },
    { value: 'system', label: 'System' },
];

// WAI-ARIA radio group pattern: the group is a single tab stop (roving
// tabindex on the checked option), and arrow keys move focus *and* select.
// Indexed by option position (v-for template-ref arrays don't guarantee order).
const buttons: (HTMLButtonElement | null)[] = [];

const onKeydown = (event: KeyboardEvent, index: number) => {
    const last = options.length - 1;
    let next: number;
    switch (event.key) {
        case 'ArrowRight':
        case 'ArrowDown':
            next = index === last ? 0 : index + 1;
            break;
        case 'ArrowLeft':
        case 'ArrowUp':
            next = index === 0 ? last : index - 1;
            break;
        case 'Home':
            next = 0;
            break;
        case 'End':
            next = last;
            break;
        default:
            return;
    }
    event.preventDefault();
    setTheme(options[next].value);
    buttons[next]?.focus();
};
</script>

<template>
    <div class="inline-flex flex-col items-end gap-1">
        <div
            role="radiogroup"
            aria-label="Theme"
            class="inline-flex items-center gap-1 rounded-full bg-gray-100 p-1"
        >
            <button
                v-for="(option, index) in options"
                :key="option.value"
                :ref="(el) => (buttons[index] = el as HTMLButtonElement | null)"
                type="button"
                role="radio"
                :aria-checked="preference === option.value"
                :tabindex="preference === option.value ? 0 : -1"
                :aria-label="option.label"
                :title="option.label"
                class="flex items-center justify-center rounded-full transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                :class="[
                    compact ? 'h-9 w-9' : 'min-h-[44px] min-w-[44px]',
                    preference === option.value
                        ? 'bg-surface text-link shadow-sm'
                        : 'text-gray-500 hover:text-gray-700',
                ]"
                @click="setTheme(option.value)"
                @keydown="onKeydown($event, index)"
            >
                <!-- Light: sun -->
                <svg v-if="option.value === 'light'" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                    <circle cx="12" cy="12" r="4" stroke-width="2" />
                    <path
                        stroke-linecap="round"
                        stroke-width="2"
                        d="M12 3v2m0 14v2m9-9h-2M5 12H3m15.364-6.364l-1.414 1.414M7.05 16.95l-1.414 1.414m12.728 0l-1.414-1.414M7.05 7.05L5.636 5.636"
                    />
                </svg>

                <!-- Dark: moon -->
                <svg v-else-if="option.value === 'dark'" class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M12 3a9 9 0 109 9 7 7 0 01-9-9z" />
                </svg>

                <!-- System: monitor -->
                <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                    <rect x="3" y="4" width="18" height="12" rx="1.5" stroke-width="2" />
                    <path stroke-linecap="round" stroke-width="2" d="M8 20h8M12 16v4" />
                </svg>
            </button>
        </div>
        <p v-if="saveError" role="alert" class="max-w-[16rem] text-right text-xs text-red-700">
            {{ saveError }}
        </p>
    </div>
</template>
