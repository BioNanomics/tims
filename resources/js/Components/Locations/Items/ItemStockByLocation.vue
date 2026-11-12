<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * "Stock by Location" card for items tracked per storage location: totals, how stock is
 * spread across locations, and per-location quantities, alert status and actions.
 */

export interface StockLocation {
    id: number;
    path: string;
    type?: 'bin' | 'robot';
    pivot?: {
        quantity: number;
        restock_threshold: number | null;
    };
}

export interface StockCheckout {
    quantity: number;
    storage_location_id: number | null;
    is_tracking_only?: boolean | null;
}

const props = defineProps<{
    locationId: number;
    storageLocations: StockLocation[];
    activeCheckouts: StockCheckout[];
    quantityOnHand: number;
    checkedOutQuantity: number;
    availableQuantity: number;
    canAdjustStock: boolean;
    canPutOnRobot: boolean;
    canTakeOffRobot: boolean;
}>();

const emit = defineEmits<{
    putOnRobot: [];
    takeOffRobot: [robotStorageLocationId: number];
    checkout: [storageLocationId: number];
    adjust: [storageLocationId: number];
    move: [storageLocationId: number | null];
}>();

// Bar colors per location (storage), robots always amber.
const STORAGE_COLORS = ['bg-indigo-500', 'bg-sky-400', 'bg-violet-400', 'bg-teal-400', 'bg-indigo-300', 'bg-sky-300'];

const rows = computed(() => {
    let storageIndex = 0;

    return props.storageLocations
        .map(loc => {
            const isRobot = loc.type === 'robot';
            const held = loc.pivot?.quantity ?? 0;
            const checkedOut = props.activeCheckouts
                .filter(c => !c.is_tracking_only && c.storage_location_id === loc.id)
                .reduce((sum, c) => sum + c.quantity, 0);
            const onShelf = held - checkedOut;
            const threshold = loc.pivot?.restock_threshold ?? null;

            return {
                id: loc.id,
                path: loc.path,
                isRobot,
                held,
                checkedOut,
                onShelf,
                threshold,
                isLow: threshold !== null && onShelf <= threshold,
                color: isRobot ? 'bg-amber-400' : STORAGE_COLORS[storageIndex++ % STORAGE_COLORS.length],
            };
        })
        // Storage first (fullest first), robots last.
        .sort((a, b) => Number(a.isRobot) - Number(b.isRobot) || b.held - a.held || a.path.localeCompare(b.path));
});

const onRobots = computed(() => rows.value.filter(r => r.isRobot).reduce((sum, r) => sum + r.held, 0));
const hasRobots = computed(() => rows.value.some(r => r.isRobot));
const totalHeld = computed(() => rows.value.reduce((sum, r) => sum + Math.max(0, r.held), 0));
const canMove = computed(() => props.canAdjustStock && rows.value.length >= 2);
const lowCount = computed(() => rows.value.filter(r => r.isLow).length);

const barWidth = (held: number) => (totalHeld.value > 0 ? `${(Math.max(0, held) / totalHeld.value) * 100}%` : '0%');
</script>

<template>
    <section id="stock-by-location" class="overflow-hidden bg-white shadow-sm sm:rounded-lg" aria-labelledby="stock-by-location-heading">
        <div class="p-6">
            <!-- Header -->
            <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                <div>
                    <h3 id="stock-by-location-heading" class="text-lg font-medium text-gray-900">Stock by Location</h3>
                    <p class="text-sm text-gray-500">
                        {{ rows.length }} {{ rows.length === 1 ? 'location' : 'locations' }}
                        <span v-if="lowCount > 0" class="text-red-600 font-medium">· {{ lowCount }} low</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                <button
                    v-if="canPutOnRobot"
                    type="button"
                    @click="emit('putOnRobot')"
                    class="inline-flex items-center gap-1.5 px-4 py-2 min-h-[44px] rounded-md border border-amber-300 bg-amber-50 text-sm font-medium text-amber-900 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2"
                >
                    🤖 Put on robot
                </button>
                <button
                    v-if="canMove"
                    type="button"
                    @click="emit('move', null)"
                    class="inline-flex items-center gap-2 px-4 py-2 min-h-[44px] bg-white border border-gray-300 rounded-md text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    <svg class="h-4 w-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                    </svg>
                    Move stock
                </button>
                </div>
            </div>

            <!-- Totals -->
            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-5">
                <div class="rounded-lg bg-gray-50 px-4 py-3">
                    <dt class="text-xs font-medium text-gray-500">On hand</dt>
                    <dd class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">{{ quantityOnHand }}</dd>
                </div>
                <div class="rounded-lg bg-gray-50 px-4 py-3">
                    <dt class="text-xs font-medium text-gray-500">{{ hasRobots ? 'On robots' : 'In storage' }}</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums" :class="hasRobots ? 'text-amber-700' : 'text-gray-900'">
                        {{ hasRobots ? onRobots : quantityOnHand }}
                    </dd>
                </div>
                <div class="rounded-lg bg-gray-50 px-4 py-3">
                    <dt class="text-xs font-medium text-gray-500">Checked out</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums" :class="checkedOutQuantity > 0 ? 'text-orange-600' : 'text-gray-900'">
                        {{ checkedOutQuantity }}
                    </dd>
                </div>
                <div class="rounded-lg bg-gray-50 px-4 py-3">
                    <dt class="text-xs font-medium text-gray-500">Available</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums" :class="availableQuantity > 0 ? 'text-green-600' : 'text-red-600'">
                        {{ availableQuantity }}
                    </dd>
                </div>
            </dl>

            <!-- Distribution -->
            <div v-if="totalHeld > 0" class="mb-5">
                <div class="flex h-3 w-full overflow-hidden rounded-full bg-gray-100" role="img" :aria-label="rows.map(r => `${r.path}: ${r.held}`).join(', ')">
                    <div
                        v-for="row in rows.filter(r => r.held > 0)"
                        :key="row.id"
                        :class="[row.color, 'h-full border-r border-white last:border-r-0']"
                        :style="{ width: barWidth(row.held) }"
                        :title="`${row.path}: ${row.held}`"
                    />
                </div>
            </div>

            <!-- Desktop table -->
            <div class="hidden md:block overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Location</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Held</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Checked out</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">On shelf</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Alert</th>
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <tr v-for="row in rows" :key="row.id" :class="row.isLow ? 'bg-red-50/40' : ''">
                            <td class="px-4 py-3 text-sm">
                                <div class="flex items-center gap-2">
                                    <span :class="[row.color, 'h-2.5 w-2.5 rounded-full flex-shrink-0']" aria-hidden="true" />
                                    <Link
                                        v-if="row.isRobot"
                                        :href="route('locations.robots.show', [locationId, row.id])"
                                        class="font-medium text-gray-900 hover:text-indigo-700 hover:underline"
                                        title="See all parts on this robot"
                                    >🤖 {{ row.path }}</Link>
                                    <span v-else class="font-medium text-gray-900">{{ row.path }}</span>
                                    <span v-if="row.isRobot" class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">
                                        Deployed
                                    </span>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-sm text-right tabular-nums font-semibold text-gray-900">{{ row.held }}</td>
                            <td class="px-4 py-3 text-sm text-right tabular-nums" :class="row.checkedOut > 0 ? 'text-orange-600' : 'text-gray-400'">
                                {{ row.isRobot ? '—' : row.checkedOut || '—' }}
                            </td>
                            <td class="px-4 py-3 text-sm text-right tabular-nums" :class="row.isRobot ? 'text-gray-400' : 'text-gray-900'">
                                {{ row.isRobot ? '—' : row.onShelf }}
                            </td>
                            <td class="px-4 py-3 text-sm whitespace-nowrap">
                                <span v-if="row.isLow" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800">
                                    Low · alert at ≤{{ row.threshold }}
                                </span>
                                <span v-else-if="row.threshold !== null" class="text-xs text-gray-500">Alert at ≤{{ row.threshold }}</span>
                                <span v-else class="text-gray-400">—</span>
                            </td>
                            <td class="px-4 py-3 text-sm text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-3">
                                    <button
                                        v-if="canTakeOffRobot && row.isRobot && row.held > 0"
                                        type="button"
                                        @click="emit('takeOffRobot', row.id)"
                                        class="font-medium text-amber-700 hover:text-amber-900"
                                    >Take off</button>
                                    <button
                                        v-if="!row.isRobot && row.onShelf > 0"
                                        type="button"
                                        @click="emit('checkout', row.id)"
                                        class="font-medium text-indigo-600 hover:text-indigo-900"
                                    >Check out</button>
                                    <button
                                        v-if="canAdjustStock"
                                        type="button"
                                        @click="emit('adjust', row.id)"
                                        class="font-medium text-indigo-600 hover:text-indigo-900"
                                    >Adjust</button>
                                    <button
                                        v-if="canMove && (row.isRobot ? row.held : row.onShelf) > 0"
                                        type="button"
                                        @click="emit('move', row.id)"
                                        class="font-medium text-indigo-600 hover:text-indigo-900"
                                    >Move</button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Mobile cards -->
            <ul class="md:hidden space-y-3">
                <li
                    v-for="row in rows"
                    :key="row.id"
                    :class="['rounded-lg border p-4', row.isLow ? 'border-red-200 bg-red-50/40' : 'border-gray-200']"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-2 min-w-0">
                            <span :class="[row.color, 'h-2.5 w-2.5 rounded-full flex-shrink-0']" aria-hidden="true" />
                            <Link
                                v-if="row.isRobot"
                                :href="route('locations.robots.show', [locationId, row.id])"
                                class="font-medium text-gray-900 hover:underline truncate"
                            >🤖 {{ row.path }}</Link>
                            <span v-else class="font-medium text-gray-900 truncate">{{ row.path }}</span>
                        </div>
                        <span class="text-xl font-semibold text-gray-900 tabular-nums">{{ row.held }}</span>
                    </div>
                    <p class="mt-1 text-sm text-gray-500">
                        <template v-if="row.isRobot">Deployed — on hand, not available</template>
                        <template v-else>
                            {{ row.onShelf }} on shelf<template v-if="row.checkedOut > 0"> · <span class="text-orange-600">{{ row.checkedOut }} checked out</span></template>
                        </template>
                    </p>
                    <p v-if="row.threshold !== null" class="mt-1 text-xs" :class="row.isLow ? 'text-red-700 font-medium' : 'text-gray-500'">
                        {{ row.isLow ? 'Low · ' : '' }}Alert at ≤{{ row.threshold }}
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button
                            v-if="canTakeOffRobot && row.isRobot && row.held > 0"
                            type="button"
                            @click="emit('takeOffRobot', row.id)"
                            class="min-h-[44px] px-3 rounded-md border border-amber-300 bg-amber-50 text-sm font-medium text-amber-900 hover:bg-amber-100"
                        >Take off</button>
                        <button
                            v-if="!row.isRobot && row.onShelf > 0"
                            type="button"
                            @click="emit('checkout', row.id)"
                            class="min-h-[44px] px-3 rounded-md border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        >Check out</button>
                        <button
                            v-if="canAdjustStock"
                            type="button"
                            @click="emit('adjust', row.id)"
                            class="min-h-[44px] px-3 rounded-md border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        >Adjust</button>
                        <button
                            v-if="canMove && (row.isRobot ? row.held : row.onShelf) > 0"
                            type="button"
                            @click="emit('move', row.id)"
                            class="min-h-[44px] px-3 rounded-md border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        >Move</button>
                    </div>
                </li>
            </ul>
        </div>
    </section>
</template>
