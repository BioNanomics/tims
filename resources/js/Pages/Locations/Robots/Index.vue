<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import { formatCurrency } from '@/Utils/currencyUtils';

interface RobotSummary {
    id: number;
    name: string;
    path: string;
    total_quantity: number;
    total_cost: number;
    parts_without_cost: number;
}

defineProps<{
    location: { id: number; name: string };
    robots: RobotSummary[];
}>();
</script>

<template>
    <Head :title="`Robots - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to location" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Robots</h2>
            </div>
        </template>

        <div class="py-6 sm:py-12">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div v-if="robots.length === 0" class="p-6 text-gray-600">
                        <p>No robots yet.</p>
                        <p class="mt-1 text-sm text-gray-500">
                            Mark a storage location as a robot to track the parts on it. Parts on a robot count toward
                            quantity on hand but aren't available to check out.
                        </p>
                    </div>

                    <ul v-else class="divide-y divide-gray-200">
                        <li v-for="robot in robots" :key="robot.id">
                            <Link
                                :href="route('locations.robots.show', [location.id, robot.id])"
                                class="flex items-center justify-between gap-4 p-4 sm:px-6 hover:bg-gray-50 min-h-[44px]"
                            >
                                <div class="min-w-0">
                                    <p class="font-medium text-gray-900 truncate">🤖 {{ robot.name }}</p>
                                    <p v-if="robot.path !== robot.name" class="text-sm text-gray-500 truncate">{{ robot.path }}</p>
                                </div>
                                <div class="text-right flex-shrink-0">
                                    <p class="font-semibold text-gray-900 tabular-nums">{{ formatCurrency(robot.total_cost) }}</p>
                                    <p class="text-sm text-gray-500 tabular-nums">
                                        {{ robot.total_quantity }} {{ robot.total_quantity === 1 ? 'part' : 'parts' }}
                                        <span v-if="robot.parts_without_cost > 0">· {{ robot.parts_without_cost }} without cost</span>
                                    </p>
                                </div>
                            </Link>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
