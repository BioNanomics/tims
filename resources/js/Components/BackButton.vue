<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

withDefaults(
    defineProps<{
        href: string;
        ariaLabel?: string;
    }>(),
    {
        ariaLabel: 'Go back',
    },
);
</script>

<template>
    <Link
        :href="href"
        class="text-gray-500 hover:text-gray-700 min-h-[44px] min-w-[44px] flex items-center justify-center transition duration-150 ease-in-out focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 rounded"
        :aria-label="ariaLabel"
    >
        <svg
            class="h-5 w-5"
            fill="none"
            stroke="currentColor"
            viewBox="0 0 24 24"
            xmlns="http://www.w3.org/2000/svg"
        >
            <path
                stroke-linecap="round"
                stroke-linejoin="round"
                stroke-width="2"
                d="M15 19l-7-7 7-7"
            />
        </svg>
    </Link>
</template>

