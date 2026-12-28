<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

// A team's join link, opened by someone who isn't signed in (#255).
defineProps<{
    team: { name: string; description: string | null };
    role: 'admin' | 'inventory_manager' | 'member';
    token: string;
}>();

const roleLabels = { admin: 'an admin', inventory_manager: 'an inventory manager', member: 'a member' };
const buttonClass =
    'flex min-h-[44px] w-full items-center justify-center rounded-md border px-4 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2';
</script>

<template>
    <GuestLayout>
        <Head :title="`Join ${team.name}`" />

        <h1 class="break-words text-center text-xl font-semibold text-gray-900">Join {{ team.name }}</h1>
        <p v-if="team.description" class="mt-2 break-words text-center text-sm text-gray-500">{{ team.description }}</p>
        <p class="mt-3 text-center text-sm text-gray-600">
            You've been invited to join this team as {{ roleLabels[role] }}. A team admin will approve your request.
        </p>

        <div class="mt-6 space-y-3">
            <Link :href="route('register', { join_link: token })" :class="[buttonClass, 'border-transparent bg-brand-600 text-white hover:bg-brand-700']">
                Create account
            </Link>
            <Link :href="route('login')" :class="[buttonClass, 'border-gray-300 text-gray-700 hover:bg-gray-50']">
                I already have an account
            </Link>
        </div>
    </GuestLayout>
</template>
