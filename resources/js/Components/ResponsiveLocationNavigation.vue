<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

interface Location {
    id: number;
    name: string;
}

const page = usePage();

const locations = computed<Location[]>(() => {
    return (page.props.locations as Location[]) || [];
});

// Get current location from route parameters if on a location page
const currentLocationId = computed(() => {
    const routeName = route().current() || '';
    if (routeName.startsWith('locations.') && route().params.location) {
        return Number(route().params.location);
    }
    return null;
});

// Get current section from route name
const currentSection = computed(() => {
    const routeName = route().current() || '';
    if (routeName.includes('.items.')) return 'items';
    if (routeName.includes('.categories.')) return 'categories';
    if (routeName.includes('.vendors.')) return 'vendors';
    if (routeName.includes('.checkouts.')) return 'checkouts';
    if (routeName.includes('.transfers.')) return 'transfers';
    return null;
});

const expandedLocationId = ref<number | null>(null);

const toggleLocation = (locationId: number) => {
    expandedLocationId.value = expandedLocationId.value === locationId ? null : locationId;
};

const subMenuItems = [
    { key: 'items', label: 'Items', route: 'locations.items.index' },
    { key: 'categories', label: 'Categories', route: 'locations.categories.index' },
    { key: 'vendors', label: 'Vendors', route: 'locations.vendors.index' },
    { key: 'checkouts', label: 'Checkouts', route: 'locations.checkouts.index' },
    { key: 'transfers', label: 'Transfers', route: 'locations.transfers.index' },
];
</script>

<template>
    <div class="border-t border-gray-200 pt-2">
        <div class="px-4 py-2 text-xs font-semibold text-gray-400 uppercase tracking-wider">
            Locations
        </div>

        <!-- Location list with expandable sub-menus -->
        <div v-for="location in locations" :key="location.id">
            <button
                type="button"
                @click="toggleLocation(location.id)"
                class="w-full flex items-center justify-between px-4 py-2 text-left transition-colors"
                :class="currentLocationId === location.id
                    ? 'bg-indigo-50 border-l-4 border-indigo-400 text-indigo-700 font-medium'
                    : 'border-l-4 border-transparent text-gray-600 hover:bg-gray-50 hover:text-gray-800 hover:border-gray-300'"
            >
                <span class="flex items-center text-base">
                    <svg class="h-5 w-5 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                    <span class="truncate">{{ location.name }}</span>
                </span>
                <svg
                    class="h-5 w-5 flex-shrink-0 transition-transform"
                    :class="{ 'rotate-180': expandedLocationId === location.id }"
                    fill="currentColor"
                    viewBox="0 0 20 20"
                >
                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                </svg>
            </button>

            <!-- Expanded sub-menu -->
            <Transition
                enter-active-class="transition ease-out duration-100"
                enter-from-class="opacity-0 max-h-0"
                enter-to-class="opacity-100 max-h-96"
                leave-active-class="transition ease-in duration-75"
                leave-from-class="opacity-100 max-h-96"
                leave-to-class="opacity-0 max-h-0"
            >
                <div v-show="expandedLocationId === location.id" class="overflow-hidden bg-gray-50">
                    <Link
                        v-for="item in subMenuItems"
                        :key="item.key"
                        :href="route(item.route, location.id)"
                        class="block pl-12 pr-4 py-2 text-base transition-colors"
                        :class="currentLocationId === location.id && currentSection === item.key
                            ? 'bg-indigo-100 text-indigo-800 font-medium'
                            : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900'"
                    >
                        {{ item.label }}
                    </Link>
                </div>
            </Transition>
        </div>

        <!-- Empty state -->
        <div v-if="locations.length === 0" class="px-4 py-3 text-base text-gray-500 italic">
            No locations available
        </div>

        <!-- Link to all locations -->
        <Link
            :href="route('locations.index')"
            class="block px-4 py-2 text-base border-l-4 transition-colors"
            :class="route().current('locations.index')
                ? 'bg-indigo-50 border-indigo-400 text-indigo-700 font-medium'
                : 'border-transparent text-gray-600 hover:bg-gray-50 hover:text-gray-800 hover:border-gray-300'"
        >
            <span class="flex items-center">
                <svg class="h-5 w-5 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
                </svg>
                View All Locations
            </span>
        </Link>
    </div>
</template>

