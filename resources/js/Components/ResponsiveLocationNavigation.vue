<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';

interface Location {
    id: number;
    name: string;
    role?: string;
    is_favorite?: boolean;
    is_member?: boolean;
}

const page = usePage();

const locations = computed<Location[]>(() => {
    return (page.props.locations as Location[]) || [];
});

const trustedLocations = computed<Location[]>(() => {
    return (page.props.trustedLocations as Location[]) || [];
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
    if (routeName.includes('.vendors.')) return 'vendors';
    if (routeName.includes('.checkouts.')) return 'checkouts';
    if (routeName.includes('.robots.')) return 'robots';
    if (routeName.includes('.transfers.')) return 'transfers';
    if (routeName.includes('.users.')) return 'members';
    // Settings sections
    if (routeName.includes('.categories.')) return 'categories';
    if (routeName.includes('.trust-relationships.') || routeName.includes('.trust-accounts.')) return 'trust';
    if (routeName.includes('.storage-locations.')) return 'storage';
    return null;
});

// Check if we're in a settings section
const isInSettingsSection = computed(() => {
    return ['members', 'categories', 'trust', 'storage'].includes(currentSection.value || '');
});

const expandedLocationId = ref<number | null>(null);
const expandedSettingsLocationId = ref<number | null>(null);

const toggleLocation = (locationId: number) => {
    expandedLocationId.value = expandedLocationId.value === locationId ? null : locationId;
    // Reset settings expansion when switching locations
    if (expandedLocationId.value !== locationId) {
        expandedSettingsLocationId.value = null;
    }
};

const toggleSettings = (locationId: number) => {
    expandedSettingsLocationId.value = expandedSettingsLocationId.value === locationId ? null : locationId;
};

// Track optimistic favorite states
const optimisticFavorites = ref<Record<number, boolean>>({});

const isGlobalAdmin = computed(() => page.props.auth?.isGlobalAdmin ?? false);

function canFavorite(location: Location): boolean {
    // Global admins can only favorite locations where they are actual members
    if (isGlobalAdmin.value) {
        return location.is_member ?? false;
    }
    // Regular users can favorite all their locations
    return true;
}

function toggleFavorite(location: Location, event: Event) {
    event.preventDefault();
    event.stopPropagation();

    // Don't allow favoriting if user is not a member
    if (!canFavorite(location)) {
        return;
    }

    const currentState = optimisticFavorites.value[location.id] ?? location.is_favorite ?? false;
    const newState = !currentState;

    // Optimistically update UI
    optimisticFavorites.value[location.id] = newState;

    // Make the request
    const method = newState ? 'post' : 'delete';
    router[method](route(`locations.favorite.${newState ? 'store' : 'destroy'}`, location.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onError: () => {
            // Revert on error
            optimisticFavorites.value[location.id] = currentState;
        },
        onSuccess: () => {
            // Clear optimistic state on success (server state is now correct)
            delete optimisticFavorites.value[location.id];
        },
    });
}

function isFavorite(location: Location): boolean {
    return optimisticFavorites.value[location.id] ?? location.is_favorite ?? false;
}

const subMenuItems = [
    { key: 'items', label: 'Items', route: 'locations.items.index', minRole: 'member' },
    { key: 'vendors', label: 'Vendors', route: 'locations.vendors.index', minRole: 'member' },
    { key: 'checkouts', label: 'Checkouts', route: 'locations.checkouts.index', minRole: 'member' },
    { key: 'robots', label: 'Robots', route: 'locations.robots.index', minRole: 'member' },
    { key: 'shopping-list', label: 'Shopping List', route: 'locations.shopping-list.index', minRole: 'member' },
    { key: 'purchase-orders', label: 'Purchase Orders', route: 'locations.purchase-orders.index', minRole: 'member' },
    { key: 'finances', label: 'Finances', route: 'locations.finances.index', minRole: 'member' },
    { key: 'transfers', label: 'Transfers', route: 'locations.transfers.index', minRole: 'inventory_manager' },
];

const settingsMenuItems = [
    { key: 'members', label: 'Members', route: 'locations.users.index', minRole: 'admin' },
    { key: 'categories', label: 'Categories', route: 'locations.categories.index', minRole: 'inventory_manager' },
    { key: 'trust', label: 'Trust Relationships', route: 'locations.trust-relationships.index', minRole: 'inventory_manager' },
    { key: 'storage', label: 'Storage Locations', route: 'locations.storage-locations.index', minRole: 'inventory_manager' },
];

// Role hierarchy for permission checking
const roleHierarchy: Record<string, number> = {
    'global_admin': 99,
    'owner': 5,
    'co_owner': 4,
    'admin': 3,
    'inventory_manager': 2,
    'member': 1,
};

// Check if user has required role for a location
const hasRole = (location: Location, minRole: string): boolean => {
    const isGlobalAdmin = (page.props.auth as any)?.isGlobalAdmin ?? false;
    if (isGlobalAdmin) return true;

    const userRole = location.role || 'member';
    return (roleHierarchy[userRole] || 0) >= (roleHierarchy[minRole] || 0);
};

// Filter sub-menu items based on user's role for a location
const getSubMenuItems = (location: Location) => {
    return subMenuItems.filter(item => hasRole(location, item.minRole));
};

// Filter settings menu items based on user's role for a location
const getSettingsMenuItems = (location: Location) => {
    return settingsMenuItems.filter(item => hasRole(location, item.minRole));
};
</script>

<template>
    <div class="border-t border-gray-200 pt-2">
        <div class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
            Locations
        </div>

        <!-- Location list with expandable sub-menus -->
        <div v-for="location in locations" :key="location.id">
            <div
                class="w-full flex items-center justify-between transition-colors min-w-0"
                :class="currentLocationId === location.id
                    ? 'bg-brand-50 border-l-4 border-brand-400 text-brand-fg'
                    : 'border-l-4 border-transparent text-gray-600 hover:bg-gray-50 hover:text-gray-800 hover:border-gray-300'"
            >
                <!-- Favorite star button - only show for members -->
                <button
                    v-if="canFavorite(location)"
                    @click="(e) => toggleFavorite(location, e)"
                    type="button"
                    class="flex-shrink-0 px-3 py-2 hover:bg-gray-100 transition-colors"
                    :class="currentLocationId === location.id ? 'hover:bg-brand-100' : ''"
                    :aria-label="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                    :title="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                >
                    <!-- Filled star for favorites -->
                    <svg v-if="isFavorite(location)" class="h-5 w-5 text-yellow-800" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" />
                    </svg>
                    <!-- Outline star for non-favorites -->
                    <svg v-else class="h-5 w-5 text-gray-500 hover:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z" />
                    </svg>
                </button>
                <!-- Spacer for non-members to maintain alignment -->
                <div v-else class="flex-shrink-0 w-11"></div>

                <!-- Location toggle button -->
                <button
                    type="button"
                    @click="toggleLocation(location.id)"
                    class="flex-1 flex items-center justify-between py-2 pr-4 text-left transition-colors min-w-0"
                    :class="currentLocationId === location.id ? 'font-medium' : ''"
                    :title="location.name"
                >
                    <span class="flex items-center text-base min-w-0 flex-1">
                        <svg class="h-5 w-5 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                        </svg>
                        <span class="truncate">{{ location.name }}</span>
                    </span>
                    <svg
                        class="h-5 w-5 flex-shrink-0 transition-transform ml-2"
                        :class="{ 'rotate-180': expandedLocationId === location.id }"
                        fill="currentColor"
                        viewBox="0 0 20 20"
                    >
                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                    </svg>
                </button>
            </div>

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
                    <!-- Main menu items -->
                    <Link
                        v-for="item in getSubMenuItems(location)"
                        :key="item.key"
                        :href="route(item.route, location.id)"
                        class="block pl-12 pr-4 py-2 text-base transition-colors"
                        :class="currentLocationId === location.id && currentSection === item.key
                            ? 'bg-brand-100 text-brand-800 font-medium'
                            : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900'"
                    >
                        {{ item.label }}
                    </Link>

                    <!-- Settings expandable section -->
                    <button
                        v-if="getSettingsMenuItems(location).length > 0"
                        type="button"
                        @click.stop="toggleSettings(location.id)"
                        class="w-full flex items-center justify-between pl-12 pr-4 py-2 text-base text-left transition-colors"
                        :class="currentLocationId === location.id && isInSettingsSection
                            ? 'bg-brand-50 text-brand-fg font-medium'
                            : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900'"
                    >
                        <span class="flex items-center">
                            <svg class="h-5 w-5 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                            </svg>
                            Settings
                        </span>
                        <svg
                            class="h-4 w-4 flex-shrink-0 transition-transform"
                            :class="{ 'rotate-180': expandedSettingsLocationId === location.id }"
                            fill="currentColor"
                            viewBox="0 0 20 20"
                        >
                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                        </svg>
                    </button>

                    <!-- Settings sub-items -->
                    <Transition
                        enter-active-class="transition ease-out duration-100"
                        enter-from-class="opacity-0 max-h-0"
                        enter-to-class="opacity-100 max-h-48"
                        leave-active-class="transition ease-in duration-75"
                        leave-from-class="opacity-100 max-h-48"
                        leave-to-class="opacity-0 max-h-0"
                    >
                        <div v-show="expandedSettingsLocationId === location.id" class="overflow-hidden bg-gray-100">
                            <Link
                                v-for="item in getSettingsMenuItems(location)"
                                :key="item.key"
                                :href="route(item.route, location.id)"
                                class="block pl-16 pr-4 py-2 text-base transition-colors"
                                :class="currentLocationId === location.id && currentSection === item.key
                                    ? 'bg-brand-100 text-brand-800 font-medium'
                                    : 'text-gray-500 hover:bg-gray-200 hover:text-gray-900'"
                            >
                                {{ item.label }}
                            </Link>
                        </div>
                    </Transition>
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
                ? 'bg-brand-50 border-brand-400 text-brand-fg font-medium'
                : 'border-transparent text-gray-600 hover:bg-gray-50 hover:text-gray-800 hover:border-gray-300'"
        >
            <span class="flex items-center">
                <svg class="h-5 w-5 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
                </svg>
                View All Locations
            </span>
        </Link>

        <!-- Trusted Locations Section -->
        <div v-if="trustedLocations.length > 0" class="border-t border-gray-200 pt-2 mt-2">
            <div class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
                Trusted Locations
            </div>
            <Link
                v-for="location in trustedLocations"
                :key="'trusted-' + location.id"
                :href="route('trusted-inventory.index', location.id)"
                class="block px-4 py-2 text-base border-l-4 border-transparent text-gray-600 hover:bg-gray-50 hover:text-gray-800 hover:border-gray-300 transition-colors"
                :title="location.name"
            >
                <span class="flex items-center min-w-0">
                    <svg class="h-5 w-5 mr-2 flex-shrink-0 text-green-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                    </svg>
                    <span class="truncate">{{ location.name }}</span>
                </span>
            </Link>
        </div>
    </div>
</template>

