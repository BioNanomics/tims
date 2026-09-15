<script setup lang="ts">
import { computed, onMounted, onUnmounted, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { getHelpContent, type HelpContent } from '@/composables/useHelp';

const props = withDefaults(
    defineProps<{
        show?: boolean;
        routeName?: string;
    }>(),
    {
        show: false,
        routeName: '',
    },
);

const emit = defineEmits(['close']);

const page = usePage();
const helpContent = computed<HelpContent>(() => getHelpContent(props.routeName));

// Get current location from page props (if on a location-scoped page)
const currentLocation = computed(() => {
    const location = page.props.location as { id: number; name: string } | undefined;
    return location;
});

// Generate route URL with location parameter if needed
const getRouteUrl = (routeName: string): string => {
    // If route starts with 'locations.' and we have a current location, pass it as parameter
    if (routeName.startsWith('locations.') && currentLocation.value) {
        return route(routeName, currentLocation.value.id);
    }
    // Otherwise, just use the route name without parameters
    return route(routeName);
};

const close = () => {
    emit('close');
};

const closeOnEscape = (e: KeyboardEvent) => {
    if (e.key === 'Escape' && props.show) {
        e.preventDefault();
        close();
    }
};

watch(
    () => props.show,
    (newValue) => {
        if (newValue) {
            document.body.style.overflow = 'hidden';
        } else {
            document.body.style.overflow = '';
        }
    },
);

onMounted(() => document.addEventListener('keydown', closeOnEscape));

onUnmounted(() => {
    document.removeEventListener('keydown', closeOnEscape);
    document.body.style.overflow = '';
});
</script>

<template>
    <!-- Backdrop -->
    <Transition
        enter-active-class="ease-out duration-300"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="ease-in duration-200"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-show="show"
            class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity z-40"
            @click="close"
            aria-hidden="true"
        />
    </Transition>

    <!-- Side Panel -->
    <Transition
        enter-active-class="transform transition ease-in-out duration-300"
        enter-from-class="translate-x-full"
        enter-to-class="translate-x-0"
        leave-active-class="transform transition ease-in-out duration-300"
        leave-from-class="translate-x-0"
        leave-to-class="translate-x-full"
    >
        <div
            v-show="show"
            class="fixed inset-y-0 right-0 flex max-w-full z-50"
            role="dialog"
            aria-modal="true"
            aria-labelledby="help-panel-title"
        >
            <div class="w-screen max-w-md sm:max-w-lg">
                <div class="flex h-full flex-col bg-surface shadow-xl">
                    <!-- Header -->
                    <div class="bg-indigo-600 px-4 py-6 sm:px-6">
                        <div class="flex items-center justify-between">
                            <h2
                                id="help-panel-title"
                                class="text-lg font-semibold text-white"
                            >
                                {{ helpContent.title }}
                            </h2>
                            <button
                                type="button"
                                class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-md text-indigo-200 hover:text-white focus:outline-none focus:ring-2 focus:ring-white transition-colors duration-150"
                                @click="close"
                                aria-label="Close help panel"
                            >
                                <svg
                                    class="h-6 w-6"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                        <p class="mt-2 text-sm text-indigo-100">
                            {{ helpContent.description }}
                        </p>
                    </div>

                    <!-- Content -->
                    <div class="flex-1 overflow-y-auto px-4 py-6 sm:px-6">
                        <div class="space-y-6">
                            <!-- Help Sections -->
                            <div
                                v-for="(section, index) in helpContent.sections"
                                :key="index"
                                class="space-y-3"
                            >
                                <h3 class="text-base font-semibold text-gray-900">
                                    {{ section.title }}
                                </h3>
                                <p class="text-sm text-gray-600">
                                    {{ section.content }}
                                </p>
                                <ul
                                    v-if="section.items && section.items.length > 0"
                                    class="list-disc list-inside space-y-1 text-sm text-gray-600 ml-2"
                                >
                                    <li v-for="(item, itemIndex) in section.items" :key="itemIndex">
                                        {{ item }}
                                    </li>
                                </ul>
                            </div>

                            <!-- Related Links -->
                            <div
                                v-if="helpContent.relatedLinks && helpContent.relatedLinks.length > 0"
                                class="border-t border-gray-200 pt-6"
                            >
                                <h3 class="text-base font-semibold text-gray-900 mb-3">
                                    Related Pages
                                </h3>
                                <div class="space-y-2">
                                    <Link
                                        v-for="(link, linkIndex) in helpContent.relatedLinks"
                                        :key="linkIndex"
                                        :href="getRouteUrl(link.routeName)"
                                        class="block p-3 rounded-md border border-gray-200 hover:border-indigo-500 hover:bg-indigo-50 transition-colors duration-150 group"
                                        @click="close"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span class="text-sm font-medium text-gray-900 group-hover:text-indigo-600">
                                                {{ link.label }}
                                            </span>
                                            <svg
                                                class="h-4 w-4 text-gray-400 group-hover:text-indigo-600"
                                                fill="none"
                                                viewBox="0 0 24 24"
                                                stroke="currentColor"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="M9 5l7 7-7 7"
                                                />
                                            </svg>
                                        </div>
                                        <p
                                            v-if="link.description"
                                            class="mt-1 text-xs text-gray-500"
                                        >
                                            {{ link.description }}
                                        </p>
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Transition>
</template>

