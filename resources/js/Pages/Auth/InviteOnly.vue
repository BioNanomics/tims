<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    /** They followed an invitation or join link, but it doesn't work any more. */
    badLink: boolean;
}>();
</script>

<template>
    <GuestLayout>
        <Head title="Invite only" />

        <h1 class="text-lg font-semibold text-gray-900">TIMS is invite-only</h1>
        <p v-if="badLink" role="alert" class="mt-3 text-sm font-medium text-red-fg">
            This link is invalid, has expired or was already used.
        </p>
        <p class="mt-3 text-sm text-gray-600">
            To create an account, ask a team admin to email you an invitation or send you a {{ badLink ? 'new ' : '' }}join link.
        </p>
        <p class="mt-4 text-sm text-gray-600">
            Already have an account?
            <Link :href="route('login')" class="font-medium text-link hover:underline">Log in</Link>
        </p>
    </GuestLayout>
</template>
