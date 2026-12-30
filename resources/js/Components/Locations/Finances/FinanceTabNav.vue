<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{
    locationId: number;
    active: 'accounts' | 'budget' | 'transactions';
}>();

const tabs = [
    { id: 'accounts', label: 'Accounts & categories', route: 'locations.finances.index' },
    { id: 'budget', label: 'Budget', route: 'locations.finances.budget.index' },
    { id: 'transactions', label: 'Transactions', route: 'locations.finances.transactions.index' },
] as const;
</script>

<template>
    <nav class="flex gap-6 border-b border-gray-200 px-4 sm:px-0" aria-label="Finances">
        <Link
            v-for="tab in tabs"
            :key="tab.id"
            :href="route(tab.route, locationId)"
            :aria-current="active === tab.id ? 'page' : undefined"
            class="-mb-px flex min-h-[44px] items-center whitespace-nowrap border-b-2 px-1 text-sm font-medium"
            :class="active === tab.id ? 'border-brand-500 text-link' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'"
        >
            {{ tab.label }}
        </Link>
    </nav>
</template>
