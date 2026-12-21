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

const currentLocation = computed(() => {
    if (currentLocationId.value) {
        return locations.value.find(l => l.id === currentLocationId.value);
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

const open = ref(false);
const expandedLocationId = ref<number | null>(null);
const expandedSettingsLocationId = ref<number | null>(null);

const toggleDropdown = () => {
    open.value = !open.value;
    if (!open.value) {
        expandedLocationId.value = null;
        expandedSettingsLocationId.value = null;
    }
};

const closeDropdown = () => {
    open.value = false;
    expandedLocationId.value = null;
    expandedSettingsLocationId.value = null;
};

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

// Close on Escape
const closeOnEscape = (e: KeyboardEvent) => {
    if (open.value && e.key === 'Escape') {
        closeDropdown();
    }
};

// Register event listener
import { onMounted, onUnmounted } from 'vue';
onMounted(() => document.addEventListener('keydown', closeOnEscape));
onUnmounted(() => document.removeEventListener('keydown', closeOnEscape));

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
    <div class="relative">
        <!-- Split Button: Location Name (Link) + Dropdown Toggle (Chevron) -->
        <div class="inline-flex items-center rounded-md bg-surface border border-transparent">
            <!-- Location Name Link (navigates to location page) -->
            <Link
                v-if="currentLocation"
                :href="route('locations.show', currentLocation.id)"
                class="inline-flex items-center px-3 py-2 text-sm leading-4 font-medium text-gray-500 hover:text-link focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 rounded-md transition ease-in-out duration-150 cursor-pointer max-w-[200px]"
                :class="{ 'text-gray-900': open }"
                :title="currentLocation.name"
            >
                <svg class="h-4 w-4 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                </svg>
                <span class="truncate">{{ currentLocation.name }}</span>
            </Link>

            <!-- Fallback when no current location (just shows "Locations" text) -->
            <span
                v-else
                class="inline-flex items-center px-3 py-2 text-sm leading-4 font-medium text-gray-500"
            >
                <svg class="h-4 w-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                </svg>
                <span>Locations</span>
            </span>

            <!-- Dropdown Toggle Button (chevron only) -->
            <button
                type="button"
                @click="toggleDropdown"
                class="inline-flex items-center px-2 py-2 text-sm leading-4 font-medium text-gray-500 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 rounded-md transition ease-in-out duration-150 cursor-pointer border-l border-gray-200"
                :class="{ 'text-gray-900': open }"
                aria-label="Toggle location menu"
            >
                <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                </svg>
            </button>
        </div>

        <!-- Overlay -->
        <div v-show="open" class="fixed inset-0 z-40" @click="closeDropdown"></div>

        <!-- Dropdown Menu -->
        <Transition
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0 scale-95"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="transition ease-in duration-75"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-95"
        >
            <div
                v-show="open"
                class="absolute left-0 z-50 mt-2 w-64 origin-top-left rounded-md bg-surface shadow-lg ring-1 ring-black ring-opacity-5"
            >
                <div class="py-1">
                    <!-- Location list with expandable sub-menus -->
                    <div v-for="location in locations" :key="location.id">
                        <!-- Split button: Location name (link) + Chevron (toggle) -->
                        <div
                            class="flex items-center justify-between transition-colors"
                            :class="currentLocationId === location.id
                                ? 'bg-brand-50 text-brand-fg'
                                : 'text-gray-700 hover:bg-gray-100'"
                        >
                            <!-- Favorite star button - only show for members -->
                            <button
                                v-if="canFavorite(location)"
                                @click="(e) => toggleFavorite(location, e)"
                                type="button"
                                class="flex-shrink-0 px-2 py-2 hover:bg-gray-200 transition-colors"
                                :class="currentLocationId === location.id ? 'hover:bg-brand-100' : ''"
                                :aria-label="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                                :title="isFavorite(location) ? 'Remove from favorites' : 'Add to favorites'"
                            >
                                <!-- Filled star for favorites -->
                                <svg v-if="isFavorite(location)" class="h-4 w-4 text-yellow-800" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" />
                                </svg>
                                <!-- Outline star for non-favorites -->
                                <svg v-else class="h-4 w-4 text-gray-500 hover:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z" />
                                </svg>
                            </button>
                            <!-- Spacer for non-members to maintain alignment -->
                            <div v-else class="flex-shrink-0 w-8"></div>

                            <!-- Location name link -->
                            <Link
                                :href="route('locations.show', location.id)"
                                @click="closeDropdown"
                                class="flex-1 flex items-center py-2 pr-2 text-sm cursor-pointer hover:text-link transition-colors min-w-0"
                                :class="currentLocationId === location.id ? 'font-medium' : ''"
                                :title="location.name"
                            >
                                <svg class="h-4 w-4 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                <span class="truncate">{{ location.name }}</span>
                            </Link>

                            <!-- Chevron toggle button -->
                            <button
                                type="button"
                                @click="toggleLocation(location.id)"
                                class="px-3 py-2 hover:bg-gray-200 transition-colors cursor-pointer"
                                :class="currentLocationId === location.id ? 'hover:bg-brand-100' : ''"
                                aria-label="Toggle location menu"
                            >
                                <svg
                                    class="h-4 w-4 flex-shrink-0 transition-transform"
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
                                    @click="closeDropdown"
                                    class="block pl-10 pr-4 py-2 text-sm transition-colors"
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
                                    class="w-full flex items-center justify-between pl-10 pr-4 py-2 text-sm text-left transition-colors"
                                    :class="currentLocationId === location.id && isInSettingsSection
                                        ? 'bg-brand-50 text-brand-fg font-medium'
                                        : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900'"
                                >
                                    <span class="flex items-center">
                                        <svg class="h-4 w-4 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                        Settings
                                    </span>
                                    <svg
                                        class="h-3 w-3 flex-shrink-0 transition-transform"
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
                                            @click="closeDropdown"
                                            class="block pl-16 pr-4 py-2 text-sm transition-colors"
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
                    <div v-if="locations.length === 0" class="px-4 py-3 text-sm text-gray-500 italic">
                        No locations available
                    </div>

                    <!-- Divider and link to all locations -->
                    <div class="border-t border-gray-100 mt-1 pt-1">
                        <Link
                            :href="route('locations.index')"
                            @click="closeDropdown"
                            class="block px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 hover:text-gray-900"
                        >
                            View All Locations
                        </Link>
                    </div>

                    <!-- Trusted Locations Section -->
                    <div v-if="trustedLocations.length > 0" class="border-t border-gray-100 mt-1 pt-1">
                        <div class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
                            Trusted Locations
                        </div>
                        <Link
                            v-for="location in trustedLocations"
                            :key="'trusted-' + location.id"
                            :href="route('trusted-inventory.index', location.id)"
                            @click="closeDropdown"
                            class="flex items-center px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 hover:text-gray-900 min-w-0"
                            :title="location.name"
                        >
                            <svg class="h-4 w-4 mr-2 flex-shrink-0 text-green-fg" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                            </svg>
                            <span class="truncate">{{ location.name }}</span>
                        </Link>
                    </div>
                </div>
            </div>
        </Transition>
    </div>
</template>

