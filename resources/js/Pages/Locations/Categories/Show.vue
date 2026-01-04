<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { computed } from 'vue';

interface CustomField {
    name: string;
    type: 'text' | 'number' | 'select' | 'multiselect' | 'date' | 'boolean';
    required: boolean;
    options: string[];
    sort_order?: number;
}

interface Category {
    id: number;
    name: string;
    description: string | null;
    parent_id: number | null;
    custom_fields: CustomField[] | null;
    children?: Category[];
    parent?: Category;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    category: Category;
    fullPath: string;
    can: {
        manageCategories: boolean;
    };
}>();

// Sort custom fields by sort_order, preserving original order for fields without sort_order
const sortedCustomFields = computed(() => {
    if (!props.category.custom_fields || !Array.isArray(props.category.custom_fields)) {
        return [];
    }
    const fields = props.category.custom_fields;
    // Check if any field has a sort_order set
    const hasAnySortOrder = fields.some(f => f.sort_order !== undefined && f.sort_order !== null);

    if (!hasAnySortOrder) {
        // No sort_order values - return in original order
        return fields;
    }

    // Sort by sort_order (fields without sort_order get their index position)
    return [...fields]
        .map((f, i) => ({ ...f, _sortOrder: f.sort_order ?? i * 10 }))
        .sort((a, b) => {
            if (a._sortOrder !== b._sortOrder) return a._sortOrder - b._sortOrder;
            return a.name.localeCompare(b.name);
        });
});

// Format field type for display
const formatFieldType = (type: string): string => {
    const typeLabels: Record<string, string> = {
        'text': 'Text',
        'number': 'Number',
        'date': 'Date',
        'boolean': 'Checkbox (Yes/No)',
        'select': 'Dropdown (Single)',
        'multiselect': 'Dropdown (Multi)',
    };
    return typeLabels[type] || type;
};
</script>

<template>
    <Head :title="`${category.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.categories.index', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ category.name }}
                    </h2>
                </div>
                <Link v-if="can.manageCategories" :href="route('locations.categories.edit', [location.id, category.id])" class="hidden md:block">
                    <PrimaryButton class="min-h-[44px]">Edit</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Mobile Action Button (visible only on mobile) -->
                <div v-if="can.manageCategories" class="md:hidden px-4">
                    <Link :href="route('locations.categories.edit', [location.id, category.id])" class="block">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Edit Category</PrimaryButton>
                    </Link>
                </div>

                <!-- Category Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Category Details</h3>
                        <dl class="grid grid-cols-1 gap-4">
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Full Path</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ fullPath }}</dd>
                            </div>
                            <div v-if="category.description">
                                <dt class="text-sm font-medium text-gray-500">Description</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ category.description }}</dd>
                            </div>
                            <div v-if="category.parent">
                                <dt class="text-sm font-medium text-gray-500">Parent Category</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <Link :href="route('locations.categories.show', [location.id, category.parent.id])" class="text-indigo-600 hover:text-indigo-900">
                                        {{ category.parent.name }}
                                    </Link>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Custom Fields -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Custom Fields ({{ sortedCustomFields.length }})</h3>

                        <div v-if="sortedCustomFields.length === 0" class="text-sm text-gray-500 italic">
                            No custom fields defined for this category.
                        </div>

                        <div v-else>
                            <!-- Desktop Table (hidden on mobile) -->
                            <div class="hidden md:block overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Field Name</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Required</th>
                                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Options</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="(field, index) in sortedCustomFields" :key="index">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-900">
                                                {{ field.name }}
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                {{ formatFieldType(field.type) }}
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <span v-if="field.required" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                    Yes
                                                </span>
                                                <span v-else class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800">
                                                    No
                                                </span>
                                            </td>
                                            <td class="px-4 py-3 text-sm text-gray-500">
                                                <template v-if="field.type === 'select' || field.type === 'multiselect'">
                                                    <span v-if="field.options && field.options.length > 0" class="text-xs">
                                                        {{ field.options.join(', ') }}
                                                    </span>
                                                    <span v-else class="text-gray-400 italic">No options defined</span>
                                                </template>
                                                <span v-else class="text-gray-400">—</span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Mobile Cards (visible only on mobile) -->
                            <div class="md:hidden space-y-4">
                                <div v-for="(field, index) in sortedCustomFields" :key="index" class="border border-gray-200 rounded-lg p-4">
                                    <div class="space-y-3">
                                        <div>
                                            <dt class="text-xs font-medium text-gray-500 uppercase">Field Name</dt>
                                            <dd class="mt-1 text-sm font-semibold text-gray-900">{{ field.name }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-gray-500 uppercase">Type</dt>
                                            <dd class="mt-1 text-sm text-gray-900">{{ formatFieldType(field.type) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-gray-500 uppercase">Required</dt>
                                            <dd class="mt-1">
                                                <span v-if="field.required" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                    Yes
                                                </span>
                                                <span v-else class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800">
                                                    No
                                                </span>
                                            </dd>
                                        </div>
                                        <div v-if="field.type === 'select' || field.type === 'multiselect'">
                                            <dt class="text-xs font-medium text-gray-500 uppercase">Options</dt>
                                            <dd class="mt-1 text-sm text-gray-900">
                                                <span v-if="field.options && field.options.length > 0">
                                                    {{ field.options.join(', ') }}
                                                </span>
                                                <span v-else class="text-gray-400 italic">No options defined</span>
                                            </dd>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Subcategories -->
                <div v-if="category.children && category.children.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Subcategories ({{ category.children.length }})</h3>
                        <ul class="divide-y divide-gray-200">
                            <li v-for="child in category.children" :key="child.id" class="py-4">
                                <Link :href="route('locations.categories.show', [location.id, child.id])" class="text-indigo-600 hover:text-indigo-900 font-medium block min-h-[44px] flex items-center">
                                    {{ child.name }}
                                </Link>
                                <p v-if="child.description" class="mt-1 text-sm text-gray-500">{{ child.description }}</p>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

