<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import { formatCurrency, formatUnitPrice } from '@/Utils/currencyUtils';
import TakeOffRobotModal from '@/Components/Locations/Items/TakeOffRobotModal.vue';
import { ref } from 'vue';

interface RobotPart {
    item_id: number;
    item_name: string;
    sku: string | null;
    storage_location_id: number;
    storage_location_path: string;
    quantity: number;
    unit_cost: number | null;
    extended_cost: number | null;
}

const props = defineProps<{
    location: { id: number; name: string };
    robot: { id: number; name: string; path: string };
    summary: {
        parts: RobotPart[];
        total_quantity: number;
        total_cost: number;
        parts_without_cost: number;
    };
    canCheckoutItems: boolean;
    // Where each item is kept outside robots (keyed by item id), and the team's storage locations
    itemStorageLocations: Record<number, { id: number; path: string; quantity: number }[]>;
    spareStorageLocations: { id: number; path: string }[];
}>();

// "Take off" a part: back to storage, or removed as broken / used up. The form stays on
// the page (Modal opens when `show` turns true); `takingOff` keeps its part while it closes.
const takingOff = ref<RobotPart | null>(null);
const showTakeOff = ref(false);
const startTakeOff = (part: RobotPart) => {
    takingOff.value = part;
    showTakeOff.value = true;
};
</script>

<template>
    <Head :title="`${robot.name} - ${location.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.robots.index', location.id)" aria-label="Back to robots" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">🤖 {{ robot.name }}</h2>
            </div>
        </template>

        <div class="py-6 sm:py-12">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <div class="bg-surface shadow-sm sm:rounded-lg p-4">
                        <p class="text-sm text-gray-500">Parts on robot</p>
                        <p class="text-2xl font-semibold text-gray-900 tabular-nums">{{ summary.total_quantity }}</p>
                    </div>
                    <div class="bg-surface shadow-sm sm:rounded-lg p-4">
                        <p class="text-sm text-gray-500">Total cost</p>
                        <p class="text-2xl font-semibold text-gray-900 tabular-nums">{{ formatCurrency(summary.total_cost) }}</p>
                        <p v-if="summary.parts_without_cost > 0" class="text-xs text-gray-500">
                            {{ summary.parts_without_cost }} {{ summary.parts_without_cost === 1 ? 'item has' : 'items have' }} no cost set
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <p v-if="summary.parts.length === 0" class="p-6 text-gray-600">
                        No parts on this robot. Move stock onto it from an item's page.
                    </p>

                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 sm:px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Item</th>
                                    <th class="px-4 sm:px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Location</th>
                                    <th class="px-4 sm:px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Qty</th>
                                    <th class="px-4 sm:px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Unit cost</th>
                                    <th class="px-4 sm:px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Total</th>
                                    <th v-if="canCheckoutItems" class="px-4 sm:px-6 py-3"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-surface">
                                <tr v-for="part in summary.parts" :key="`${part.item_id}-${part.storage_location_id}`">
                                    <td class="px-4 sm:px-6 py-3">
                                        <Link :href="route('locations.items.show', [location.id, part.item_id])" class="text-link hover:text-brand-800 font-medium">
                                            {{ part.item_name }}
                                        </Link>
                                        <p v-if="part.sku" class="text-xs text-gray-500 font-mono">{{ part.sku }}</p>
                                    </td>
                                    <td class="px-4 sm:px-6 py-3 text-sm text-gray-600">{{ part.storage_location_path }}</td>
                                    <td class="px-4 sm:px-6 py-3 text-right tabular-nums">{{ part.quantity }}</td>
                                    <td class="px-4 sm:px-6 py-3 text-right tabular-nums text-gray-600">{{ formatUnitPrice(part.unit_cost, '—') }}</td>
                                    <td class="px-4 sm:px-6 py-3 text-right tabular-nums font-medium">{{ formatCurrency(part.extended_cost, '—') }}</td>
                                    <td v-if="canCheckoutItems" class="px-4 sm:px-6 py-2 text-right">
                                        <button
                                            type="button"
                                            @click="startTakeOff(part)"
                                            class="inline-flex items-center whitespace-nowrap px-3 min-h-[44px] rounded-md text-sm font-medium text-amber-800 hover:bg-amber-50 hover:text-amber-900 focus:outline-none focus:ring-2 focus:ring-amber-500"
                                        >Take off</button>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-gray-50">
                                <tr>
                                    <td colspan="2" class="px-4 sm:px-6 py-3 text-sm font-medium text-gray-700">Total</td>
                                    <td class="px-4 sm:px-6 py-3 text-right tabular-nums font-semibold">{{ summary.total_quantity }}</td>
                                    <td></td>
                                    <td class="px-4 sm:px-6 py-3 text-right tabular-nums font-semibold">{{ formatCurrency(summary.total_cost) }}</td>
                                    <td v-if="canCheckoutItems"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <TakeOffRobotModal
            v-if="canCheckoutItems"
            :show="showTakeOff"
            :location-id="location.id"
            :item="{ id: takingOff?.item_id ?? 0, name: takingOff?.item_name ?? '' }"
            :robots="takingOff ? [{ id: takingOff.storage_location_id, path: takingOff.storage_location_path, quantity: takingOff.quantity }] : []"
            :initial-robot-id="takingOff?.storage_location_id ?? null"
            :own-locations="takingOff ? (props.itemStorageLocations[takingOff.item_id] ?? []) : []"
            :other-locations="spareStorageLocations"
            stay-on-page
            @close="showTakeOff = false"
        />
    </AuthenticatedLayout>
</template>
