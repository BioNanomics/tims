<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useTheme } from '@/composables/useTheme';
import type { PageProps } from '@/types';

interface FlashProps {
    success?: string | null;
    error?: string | null;
    warning?: string | null;
    info?: string | null;
}

const page = usePage<PageProps<{ flash: FlashProps }>>();
const flash = computed(() => page.props.flash || {});

// A failed theme save is reported here rather than next to the toggle: the
// toggle can sit in a dropdown that closes as soon as an option is clicked.
const { saveError: themeSaveError, clearSaveError } = useTheme();
const errorText = computed(() => themeSaveError.value ?? flash.value.error);

const visible = ref({
    success: false,
    error: false,
    warning: false,
    info: false,
});

type FlashType = keyof typeof visible.value;

// Auto-hide delays. Hovering or focusing a message pauses them (WCAG 2.2.1),
// so the timer restarts in full once both the pointer and focus have left.
const DURATIONS: Record<FlashType, number> = { success: 5000, error: 8000, warning: 6000, info: 5000 };
const timers: Partial<Record<FlashType, ReturnType<typeof setTimeout>>> = {};

const scheduleHide = (type: FlashType) => {
    clearTimeout(timers[type]);
    timers[type] = setTimeout(() => (visible.value[type] = false), DURATIONS[type]);
};

const container = ref<HTMLElement | null>(null);
// Tracked separately: leaving with the pointer while keyboard focus is still
// on a Dismiss button (or tabbing out while still hovering) must not resume.
let hovered = false;
let focused = false;
const isPaused = () => hovered || focused;

const pauseAutoHide = () => Object.values(timers).forEach(clearTimeout);

const resumeAutoHide = () => {
    if (isPaused()) return;
    (Object.keys(visible.value) as FlashType[]).forEach((type) => {
        if (visible.value[type]) scheduleHide(type);
    });
};

const onMouseEnter = () => {
    hovered = true;
    pauseAutoHide();
};

const onMouseLeave = () => {
    hovered = false;
    resumeAutoHide();
};

const onFocusIn = () => {
    focused = true;
    pauseAutoHide();
};

const onFocusOut = (event: FocusEvent) => {
    // Moving focus between two buttons inside the container isn't leaving.
    if (container.value?.contains(event.relatedTarget as Node | null)) return;
    focused = false;
    resumeAutoHide();
};

// Auto-show and auto-hide flash messages
watch(
    () => flash.value,
    (newFlash) => {
        (Object.keys(DURATIONS) as FlashType[]).forEach((type) => {
            if (newFlash[type]) {
                visible.value[type] = true;
                // While paused, the timer starts once hover/focus leaves.
                if (!isPaused()) scheduleHide(type);
            }
        });
    },
    { immediate: true }
);

watch(themeSaveError, (message) => {
    if (!message) return;
    visible.value.error = true;
    if (!isPaused()) scheduleHide('error');
});

// Once the error message is hidden (dismissed or timed out), drop the theme
// error so it doesn't come back on the next page.
watch(
    () => visible.value.error,
    (shown) => {
        if (!shown) clearSaveError();
    },
);

const dismiss = (type: FlashType) => {
    visible.value[type] = false;
};

// Removing the focused Dismiss button doesn't reliably fire focusout, so
// re-check whether focus is still inside once a message has fully left.
const onMessageRemoved = () => {
    if (focused && !container.value?.contains(document.activeElement)) {
        focused = false;
        resumeAutoHide();
    }
};
</script>

<template>
    <div
        ref="container"
        class="fixed top-4 right-4 z-50 space-y-2 max-w-md"
        role="status"
        aria-live="polite"
        @mouseenter="onMouseEnter"
        @mouseleave="onMouseLeave"
        @focusin="onFocusIn"
        @focusout="onFocusOut"
    >
        <!-- Success Message -->
        <Transition
            enter-active-class="transition ease-out duration-300"
            enter-from-class="opacity-0 translate-x-4"
            enter-to-class="opacity-100 translate-x-0"
            leave-active-class="transition ease-in duration-200"
            leave-from-class="opacity-100 translate-x-0"
            leave-to-class="opacity-0 translate-x-4"
            @after-leave="onMessageRemoved"
        >
            <div
                v-if="visible.success && flash.success"
                class="rounded-md bg-green-50 p-4 shadow-lg ring-1 ring-green-200"
            >
                <div class="flex">
                    <div class="flex-shrink-0">
                        <svg class="h-5 w-5 text-green-400" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.857-9.809a.75.75 0 00-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 10-1.06 1.061l2.5 2.5a.75.75 0 001.137-.089l4-5.5z" clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div class="ml-3 flex-1">
                        <p class="text-sm font-medium text-green-800">{{ flash.success }}</p>
                    </div>
                    <div class="ml-auto pl-3">
                        <button @click="dismiss('success')" class="inline-flex rounded-md bg-green-50 p-1.5 text-green-700 hover:bg-green-100">
                            <span class="sr-only">Dismiss</span>
                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                <path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Error Message -->
        <Transition
            enter-active-class="transition ease-out duration-300"
            enter-from-class="opacity-0 translate-x-4"
            enter-to-class="opacity-100 translate-x-0"
            leave-active-class="transition ease-in duration-200"
            leave-from-class="opacity-100 translate-x-0"
            leave-to-class="opacity-0 translate-x-4"
            @after-leave="onMessageRemoved"
        >
            <div
                v-if="visible.error && errorText"
                class="rounded-md bg-red-50 p-4 shadow-lg ring-1 ring-red-200"
            >
                <div class="flex">
                    <div class="flex-shrink-0">
                        <svg class="h-5 w-5 text-red-400" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div class="ml-3 flex-1">
                        <p class="text-sm font-medium text-red-800">{{ errorText }}</p>
                    </div>
                    <div class="ml-auto pl-3">
                        <button @click="dismiss('error')" class="inline-flex rounded-md bg-red-50 p-1.5 text-red-700 hover:bg-red-100">
                            <span class="sr-only">Dismiss</span>
                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                <path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </div>
</template>

