<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';

const props = withDefaults(
    defineProps<{
        align?: 'left' | 'right';
        width?: '48';
        contentClasses?: string;
    }>(),
    {
        align: 'right',
        width: '48',
        contentClasses: 'py-1 bg-surface',
    },
);

const closeOnEscape = (e: KeyboardEvent) => {
    if (open.value && e.key === 'Escape') {
        open.value = false;
    }
};

onMounted(() => document.addEventListener('keydown', closeOnEscape));
onUnmounted(() => document.removeEventListener('keydown', closeOnEscape));

const widthClass = computed(() => {
    return {
        48: 'w-full sm:w-48', // Full width on mobile, fixed width on desktop
    }[props.width.toString()];
});

const alignmentClasses = computed(() => {
    // On mobile, always center and full width
    // On desktop, use specified alignment
    if (props.align === 'left') {
        return 'sm:ltr:origin-top-left sm:rtl:origin-top-right sm:start-0 left-0 right-0 sm:right-auto origin-top';
    } else if (props.align === 'right') {
        return 'sm:ltr:origin-top-right sm:rtl:origin-top-left sm:end-0 left-0 right-0 sm:left-auto origin-top';
    } else {
        return 'origin-top left-0 right-0 sm:left-auto sm:right-auto';
    }
});

const open = ref(false);
</script>

<template>
    <div class="relative">
        <div @click="open = !open">
            <slot name="trigger" />
        </div>

        <!-- Full Screen Dropdown Overlay -->
        <div
            v-show="open"
            class="fixed inset-0 z-40"
            @click="open = false"
        ></div>

        <Transition
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0 scale-95 sm:scale-95 translate-y-2 sm:translate-y-0"
            enter-to-class="opacity-100 scale-100 translate-y-0"
            leave-active-class="transition ease-in duration-75"
            leave-from-class="opacity-100 scale-100 translate-y-0"
            leave-to-class="opacity-0 scale-95 sm:scale-95 translate-y-2 sm:translate-y-0"
        >
            <div
                v-show="open"
                class="absolute z-50 mt-2 rounded-md shadow-lg mx-4 sm:mx-0"
                :class="[widthClass, alignmentClasses]"
                style="display: none"
                @click="open = false"
            >
                <div
                    class="rounded-md ring-1 ring-black ring-opacity-5 max-h-[60vh] overflow-y-auto"
                    :class="contentClasses"
                >
                    <slot name="content" />
                </div>
            </div>
        </Transition>
    </div>
</template>
