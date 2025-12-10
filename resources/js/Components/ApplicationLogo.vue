<script setup lang="ts">
defineProps<{
    showText?: boolean;
}>();
</script>

<template>
    <div class="flex items-center gap-2">
        <!-- Inventory/Box Icon -->
        <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg" class="h-full w-auto">
            <!-- Box base -->
            <path d="M4 16L24 6L44 16V36L24 46L4 36V16Z" fill="currentColor" fill-opacity="0.1" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
            <!-- Center divider -->
            <path d="M24 6V46" stroke="currentColor" stroke-width="2"/>
            <!-- Side dividers -->
            <path d="M4 16L24 26L44 16" stroke="currentColor" stroke-width="2"/>
            <!-- Shelves/items inside -->
            <rect x="10" y="22" width="8" height="4" rx="0.5" fill="currentColor" fill-opacity="0.6"/>
            <rect x="10" y="28" width="6" height="4" rx="0.5" fill="currentColor" fill-opacity="0.4"/>
            <rect x="30" y="22" width="8" height="4" rx="0.5" fill="currentColor" fill-opacity="0.6"/>
            <rect x="32" y="28" width="6" height="4" rx="0.5" fill="currentColor" fill-opacity="0.4"/>
        </svg>
        <!-- TIMS Text -->
        <span v-if="showText" class="font-bold text-xl tracking-tight">TIMS</span>
    </div>
</template>
