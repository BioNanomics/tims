<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

defineProps<{
    canLogin?: boolean;
    canRegister?: boolean;
}>();
</script>

<template>
    <Head title="Team Inventory Management System" />
    <div class="min-h-screen bg-gradient-to-br from-brand-50 via-surface to-cyan-50 dark:from-canvas dark:via-surface dark:to-canvas">
        <!-- Header -->
        <header class="relative">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex h-20 items-center justify-between">
                    <!-- Logo -->
                    <div class="flex items-center">
                        <ApplicationLogo class="h-10 w-auto text-link" :show-text="true" />
                    </div>

                    <!-- Navigation -->
                    <nav v-if="canLogin" class="flex items-center gap-4">
                        <Link
                            v-if="$page.props.auth.user"
                            :href="route('dashboard')"
                            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 dark:hover:bg-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600 focus:ring-offset-2"
                        >
                            Go to Dashboard
                        </Link>

                        <template v-else>
                            <Link
                                :href="route('login')"
                                class="text-sm font-semibold text-gray-700 hover:text-link"
                            >
                                Log in
                            </Link>
                            <Link
                                v-if="canRegister"
                                :href="route('register')"
                                class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 dark:hover:bg-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600 focus:ring-offset-2"
                            >
                                Get Started
                            </Link>
                        </template>
                    </nav>
                </div>
            </div>
        </header>

        <!-- Hero Section -->
        <main class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="pt-16 pb-20 text-center lg:pt-24">
                <h1 class="text-4xl font-bold tracking-tight text-gray-900 sm:text-5xl md:text-6xl">
                    <span class="block">Team Inventory</span>
                    <span class="block text-link">Management System</span>
                </h1>
                <p class="mx-auto mt-6 max-w-2xl text-lg text-gray-600">
                    Organize, track, and manage your team's inventory across multiple locations.
                    From lab equipment to office supplies, TIMS keeps everything in order.
                </p>
                <div class="mt-10 flex justify-center gap-4">
                    <Link
                        v-if="canRegister && !$page.props.auth.user"
                        :href="route('register')"
                        class="rounded-lg bg-brand-600 px-6 py-3 text-base font-semibold text-white shadow-sm hover:bg-brand-700 dark:hover:bg-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600 focus:ring-offset-2"
                    >
                        Get Started
                    </Link>
                    <a href="#features" class="rounded-lg bg-surface px-6 py-3 text-base font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50">
                        Learn More
                    </a>
                </div>
            </div>

            <!-- Features Section -->
            <section id="features" class="py-20">
                <div class="text-center mb-16">
                    <h2 class="text-3xl font-bold text-gray-900">Everything You Need</h2>
                    <p class="mt-4 text-lg text-gray-600">Powerful features to manage your team's inventory efficiently</p>
                </div>

                <div class="grid gap-8 md:grid-cols-2 lg:grid-cols-3">
                    <!-- Locations -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-brand-100">
                            <svg class="h-6 w-6 text-link" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Locations</h3>
                        <p class="mt-2 text-gray-600">Create multiple inventory locations like labs, warehouses, or offices. Assign team members with different roles and permissions.</p>
                    </div>

                    <!-- Trust Relationships -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-100">
                            <svg class="h-6 w-6 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Trust Relationships</h3>
                        <p class="mt-2 text-gray-600">Establish trust between locations to enable seamless transfers. Control which locations can request or receive your items.</p>
                    </div>

                    <!-- Transfers -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-amber-100">
                            <svg class="h-6 w-6 text-amber-700" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Transfers</h3>
                        <p class="mt-2 text-gray-600">Move items between trusted locations with full tracking. Support for permanent transfers and temporary loans with return dates.</p>
                    </div>

                    <!-- Categories -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-purple-100">
                            <svg class="h-6 w-6 text-purple-700" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 6h.008v.008H6V6z" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Categories</h3>
                        <p class="mt-2 text-gray-600">Organize items with hierarchical categories. Create parent and child categories to keep your inventory well-structured.</p>
                    </div>

                    <!-- Checkouts -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-rose-100">
                            <svg class="h-6 w-6 text-rose-700" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Checkouts</h3>
                        <p class="mt-2 text-gray-600">Track who has what with the checkout system. Team members can check out items and check them back in when done.</p>
                    </div>

                    <!-- Notifications -->
                    <div class="rounded-2xl bg-surface p-8 shadow-sm ring-1 ring-gray-200">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-cyan-100">
                            <svg class="h-6 w-6 text-cyan-700" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                            </svg>
                        </div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Notifications</h3>
                        <p class="mt-2 text-gray-600">Stay informed with smart notifications for low stock alerts, transfer requests, and overdue checkouts. Customize your preferences.</p>
                    </div>
                </div>
            </section>

            <!-- How It Works Section -->
            <section class="py-20 border-t border-gray-200">
                <div class="text-center mb-16">
                    <h2 class="text-3xl font-bold text-gray-900">How It Works</h2>
                    <p class="mt-4 text-lg text-gray-600">Get started in minutes with these simple steps</p>
                </div>

                <div class="grid gap-8 md:grid-cols-4">
                    <div class="text-center">
                        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-brand-600 text-2xl font-bold text-white">1</div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Create a Location</h3>
                        <p class="mt-2 text-sm text-gray-600">Set up your first inventory location - a lab, warehouse, or office.</p>
                    </div>
                    <div class="text-center">
                        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-brand-600 text-2xl font-bold text-white">2</div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Add Your Team</h3>
                        <p class="mt-2 text-sm text-gray-600">Invite team members and assign roles like Admin, Manager, or Member.</p>
                    </div>
                    <div class="text-center">
                        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-brand-600 text-2xl font-bold text-white">3</div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Add Items</h3>
                        <p class="mt-2 text-sm text-gray-600">Create items with details like SKU, quantity, categories, and vendors.</p>
                    </div>
                    <div class="text-center">
                        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-brand-600 text-2xl font-bold text-white">4</div>
                        <h3 class="mt-6 text-lg font-semibold text-gray-900">Track Everything</h3>
                        <p class="mt-2 text-sm text-gray-600">Monitor checkouts, transfers, and stock levels in real-time.</p>
                    </div>
                </div>
            </section>

            <!-- CTA Section -->
            <section class="py-20">
                <div class="rounded-3xl bg-brand-600 px-8 py-16 text-center">
                    <h2 class="text-3xl font-bold text-white">Ready to Get Organized?</h2>
                    <p class="mt-4 text-lg text-white">Start managing your team's inventory today.</p>
                    <div class="mt-8">
                        <Link
                            v-if="canRegister && !$page.props.auth.user"
                            :href="route('register')"
                            class="rounded-lg bg-surface px-6 py-3 text-base font-semibold text-link shadow-sm hover:bg-brand-50"
                        >
                            Create Your Account
                        </Link>
                        <Link
                            v-else-if="$page.props.auth.user"
                            :href="route('dashboard')"
                            class="rounded-lg bg-surface px-6 py-3 text-base font-semibold text-link shadow-sm hover:bg-brand-50"
                        >
                            Go to Dashboard
                        </Link>
                    </div>
                </div>
            </section>
        </main>

        <!-- Footer -->
        <footer class="border-t border-gray-200 py-12">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <ApplicationLogo class="h-8 w-8 text-gray-500" aria-hidden="true" />
                        <span class="text-sm text-gray-500">Team Inventory Management System</span>
                    </div>
                    <p class="text-sm text-gray-500">© {{ new Date().getFullYear() }} TIMS. All rights reserved.</p>
                </div>
            </div>
        </footer>
    </div>
</template>
