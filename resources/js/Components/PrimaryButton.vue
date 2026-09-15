<script setup lang="ts">
withDefaults(
    defineProps<{
        type?: 'button' | 'submit' | 'reset';
        disabled?: boolean;
    }>(),
    {
        type: 'submit',
        disabled: false,
    },
);
</script>

<template>
    <button
        :type="type"
        :disabled="disabled"
        class="inline-flex items-center justify-center rounded-md border border-transparent bg-brand-600 px-4 py-2 min-h-[44px] text-xs font-semibold uppercase tracking-widest text-white transition duration-150 ease-in-out hover:brightness-[1.03] hover:shadow-md focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 active:bg-brand-700 dark:active:bg-brand-600 disabled:opacity-25"
    >
        <slot />
    </button>
</template>
