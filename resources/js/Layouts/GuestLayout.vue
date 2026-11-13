<script setup lang="ts">
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FlashMessages from '@/Components/FlashMessages.vue';
import ThemeToggle from '@/Components/ThemeToggle.vue';
import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div
        class="relative flex min-h-screen flex-col items-center bg-gradient-to-br from-brand-50 via-surface to-cyan-50 dark:from-canvas dark:via-surface dark:to-canvas pt-6 sm:justify-center sm:pt-0"
    >
        <div class="absolute right-4 top-4">
            <ThemeToggle compact />
        </div>

        <!-- Some guest-layout pages are used while logged in (e.g. Confirm
             Password, Join by token), where a theme change saves to the
             account; report a failed save there too. -->
        <FlashMessages :server-flash="false" below-toggle />

        <div>
            <Link href="/" class="flex items-center gap-2">
                <ApplicationLogo class="h-12 w-auto text-link" :show-text="true" />
            </Link>
        </div>

        <div
            class="mt-6 w-full overflow-hidden bg-surface px-6 py-4 shadow-lg ring-1 ring-gray-200 sm:max-w-md sm:rounded-xl"
        >
            <slot />
        </div>
    </div>
</template>
