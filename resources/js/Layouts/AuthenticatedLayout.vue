<script setup lang="ts">
import { ref, computed } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import LocationNavigationDropdown from '@/Components/LocationNavigationDropdown.vue';
import ResponsiveLocationNavigation from '@/Components/ResponsiveLocationNavigation.vue';
import GlobalItemSearch from '@/Components/GlobalItemSearch.vue';
import FlashMessages from '@/Components/FlashMessages.vue';
import HelpPanel from '@/Components/HelpPanel.vue';
import ThemeToggle from '@/Components/ThemeToggle.vue';
import { Link, usePage } from '@inertiajs/vue3';

const showingNavigationDropdown = ref(false);
const showingHelpPanel = ref(false);

const page = usePage();
const unreadCount = computed(() => page.props.unreadNotificationsCount as number || 0);
const currentRoute = computed(() => route().current() || '');
</script>

<template>
    <div>
        <a
            href="#main-content"
            class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-surface focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-link focus:shadow-lg focus:outline-none focus:ring-2 focus:ring-brand-500"
        >
            Skip to main content
        </a>
        <FlashMessages />
        <div class="min-h-screen bg-canvas">
            <nav
                class="border-b border-gray-100 bg-surface"
            >
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationLogo
                                        class="block h-9 w-auto fill-current text-gray-800"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links -->
                            <div
                                class="hidden space-x-4 sm:-my-px sm:ms-10 sm:flex sm:items-center"
                            >
                                <NavLink
                                    :href="route('dashboard')"
                                    :active="route().current('dashboard')"
                                >
                                    Dashboard
                                </NavLink>
                                <LocationNavigationDropdown />
                                <NavLink
                                    :href="route('notifications.index')"
                                    :active="route().current('notifications.*')"
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Notifications</span>
                                        <span
                                            v-if="unreadCount > 0"
                                            class="inline-flex items-center justify-center px-2 py-1 text-xs font-bold leading-none text-white bg-red-600 rounded-full min-w-[20px]"
                                        >
                                            {{ unreadCount > 99 ? '99+' : unreadCount }}
                                        </span>
                                    </span>
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.isGlobalAdmin"
                                    :href="route('admin.global-vendor-requests.index')"
                                    :active="route().current('admin.global-vendor-requests.*')"
                                >
                                    Admin
                                </NavLink>
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center sm:gap-2">
                            <!-- Global Item Search -->
                            <GlobalItemSearch />

                            <!-- Help Button -->
                            <button
                                type="button"
                                @click="showingHelpPanel = true"
                                class="min-h-[44px] min-w-[44px] flex items-center justify-center text-gray-500 hover:text-gray-700 rounded-full hover:bg-gray-100 transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                                :class="{ 'bg-gray-100 text-gray-700': showingHelpPanel }"
                                aria-label="Open help panel"
                                title="Help"
                            >
                                <svg
                                    class="h-5 w-5"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                                    />
                                </svg>
                            </button>

                            <!-- Settings Dropdown -->
                            <div class="relative">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center rounded-md border border-transparent bg-surface px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                                            >
                                                {{ $page.props.auth.user.name }}

                                                <svg
                                                    class="-me-0.5 ms-2 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <div class="flex items-center justify-between gap-3 px-4 py-3 md:py-2 text-base md:text-sm text-gray-700">
                                            <span>Theme</span>
                                            <ThemeToggle compact />
                                        </div>
                                        <div class="my-1 border-t border-gray-100"></div>
                                        <DropdownLink
                                            :href="route('profile.edit')"
                                        >
                                            Profile
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('notification-preferences.index')"
                                        >
                                            Notification Preferences
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Log Out
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Mobile Search & Hamburger -->
                        <div class="-me-2 flex items-center gap-2 sm:hidden">
                            <!-- Mobile Global Search (in header) -->
                            <GlobalItemSearch />

                            <!-- Mobile Help Button -->
                            <button
                                type="button"
                                @click="showingHelpPanel = true"
                                class="min-h-[44px] min-w-[44px] flex items-center justify-center text-gray-500 hover:text-gray-700 rounded-full hover:bg-gray-100 transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-brand-500"
                                :class="{ 'bg-gray-100 text-gray-700': showingHelpPanel }"
                                aria-label="Open help panel"
                            >
                                <svg
                                    class="h-5 w-5"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                                    />
                                </svg>
                            </button>

                            <!-- Hamburger -->
                            <button
                                type="button"
                                aria-label="Toggle navigation menu"
                                :aria-expanded="showingNavigationDropdown"
                                @click="
                                    showingNavigationDropdown =
                                        !showingNavigationDropdown
                                "
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-500 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-700 focus:bg-gray-100 focus:text-gray-700 focus:outline-none"
                            >
                                <svg
                                    class="h-6 w-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex':
                                                !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex':
                                                showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <ResponsiveNavLink
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Dashboard
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            :href="route('notifications.index')"
                            :active="route().current('notifications.*')"
                        >
                            <span class="flex items-center justify-between w-full">
                                <span>Notifications</span>
                                <span
                                    v-if="unreadCount > 0"
                                    class="inline-flex items-center justify-center px-2 py-1 text-xs font-bold leading-none text-white bg-red-600 rounded-full min-w-[20px]"
                                >
                                    {{ unreadCount > 99 ? '99+' : unreadCount }}
                                </span>
                            </span>
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.isGlobalAdmin"
                            :href="route('admin.global-vendor-requests.index')"
                            :active="route().current('admin.global-vendor-requests.*')"
                        >
                            Admin
                        </ResponsiveNavLink>
                    </div>

                    <!-- Responsive Location Navigation -->
                    <ResponsiveLocationNavigation />

                    <!-- Responsive Settings Options -->
                    <div
                        class="border-t border-gray-200 pb-1 pt-4"
                    >
                        <div class="px-4">
                            <div
                                class="text-base font-medium text-gray-800"
                            >
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="flex items-center justify-between gap-3 px-4 py-2">
                            <span class="text-base font-medium text-gray-600">Theme</span>
                            <ThemeToggle />
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Profile
                            </ResponsiveNavLink>
                            <ResponsiveNavLink :href="route('notification-preferences.index')">
                                Notification Preferences
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Log Out
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header
                class="bg-surface shadow"
                v-if="$slots.header"
            >
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main id="main-content" tabindex="-1" class="focus:outline-none">
                <slot />
            </main>
        </div>

        <!-- Help Panel -->
        <HelpPanel
            :show="showingHelpPanel"
            :route-name="currentRoute"
            @close="showingHelpPanel = false"
        />
    </div>
</template>
