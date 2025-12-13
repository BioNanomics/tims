<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import DangerButton from '@/Components/DangerButton.vue';

interface Checkout {
    id: number;
    quantity: number;
    checked_out_at: string;
    expected_return_at: string | null;
    user: { id: number; name: string };
}

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
    pivot?: {
        item_number: string | null;
        product_link: string | null;
    };
}

interface Category {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    sku: string | null;
    price: number;
    quantity_on_hand: number;
    restock_threshold: number;
    consumable: boolean;
    notes: string | null;
    storage_location: string | null;
    active_checkouts: Checkout[];
    categories: Category[];
    vendors: Vendor[];
    custom_field_values: Record<string, any> | null;
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    item: Item;
    canManageInventory: boolean;
    canAdjustStock: boolean;
}>();

const checkoutForm = useForm({
    quantity: 1,
    expected_return_at: '',
    notes: '',
});

const adjustForm = useForm({
    amount: 0,
    reason: '',
});

const checkout = () => {
    checkoutForm.post(route('locations.items.checkout', [props.location.id, props.item.id]), {
        onSuccess: () => checkoutForm.reset(),
    });
};

const adjust = () => {
    adjustForm.post(route('locations.items.adjust', [props.location.id, props.item.id]), {
        onSuccess: () => adjustForm.reset(),
    });
};

const returnCheckout = (checkoutId: number) => {
    router.post(route('locations.items.checkin', [props.location.id, props.item.id, checkoutId]));
};

function formatDate(dateString: string): string {
    return new Date(dateString).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

const hasCustomFields = props.item.custom_field_values && Object.keys(props.item.custom_field_values).length > 0;

function formatCustomFieldValue(value: any): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (Array.isArray(value)) {
        return value.join(', ') || '—';
    }
    return String(value);
}
</script>

<template>
    <Head :title="`${item.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.items.index', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ item.name }}</h2>
                </div>
                <Link v-if="canManageInventory" :href="route('locations.items.edit', [location.id, item.id])">
                    <PrimaryButton>Edit</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Item Details -->
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Item Details</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-if="item.sku">
                                <dt class="text-sm font-medium text-gray-500">SKU</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.sku }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Price</dt>
                                <dd class="mt-1 text-sm text-gray-900">${{ Number(item.price).toFixed(2) }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Quantity on Hand</dt>
                                <dd :class="['mt-1 text-sm font-semibold', item.quantity_on_hand <= item.restock_threshold ? 'text-red-600' : 'text-gray-900']">
                                    {{ item.quantity_on_hand }}
                                    <span v-if="item.quantity_on_hand <= item.restock_threshold" class="text-xs">(Low Stock)</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Restock Threshold</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.restock_threshold }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500">Type</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.consumable ? 'Consumable' : 'Durable' }}</dd>
                            </div>
                            <div v-if="item.storage_location">
                                <dt class="text-sm font-medium text-gray-500">Storage Location</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.storage_location }}</dd>
                            </div>
                            <div v-if="item.categories && item.categories.length > 0">
                                <dt class="text-sm font-medium text-gray-500">Categories</dt>
                                <dd class="mt-1 text-sm text-gray-900">
                                    <span v-for="(category, index) in item.categories" :key="category.id">
                                        {{ category.name }}<span v-if="index < item.categories.length - 1">, </span>
                                    </span>
                                </dd>
                            </div>
                            <div v-if="item.notes" class="sm:col-span-2">
                                <dt class="text-sm font-medium text-gray-500">Notes</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ item.notes }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Custom Fields Section -->
                <div v-if="hasCustomFields" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Custom Fields</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-for="(value, key) in item.custom_field_values" :key="key">
                                <dt class="text-sm font-medium text-gray-500">{{ key }}</dt>
                                <dd class="mt-1 text-sm text-gray-900">{{ formatCustomFieldValue(value) }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Vendors Section -->
                <div v-if="item.vendors && item.vendors.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Vendors</h3>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Vendor</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item Number</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product Link</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="vendor in item.vendors" :key="vendor.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            {{ vendor.name }}
                                            <span v-if="vendor.is_global" class="ml-1 text-xs text-gray-500">(Global)</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ vendor.pivot?.item_number || '—' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <a v-if="vendor.pivot?.product_link" :href="vendor.pivot.product_link" target="_blank" class="text-indigo-600 hover:text-indigo-900">
                                                View Product
                                            </a>
                                            <span v-else class="text-gray-500">—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    <!-- Checkout -->
                    <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <h3 class="text-lg font-medium text-gray-900 mb-4">Checkout Item</h3>
                            <form @submit.prevent="checkout" class="space-y-4">
                                <div>
                                    <InputLabel for="checkout_quantity" value="Quantity" />
                                    <TextInput id="checkout_quantity" v-model="checkoutForm.quantity" type="number" min="1" :max="item.quantity_on_hand" class="mt-1 block w-full" required />
                                </div>
                                <div>
                                    <InputLabel for="expected_return_at" value="Expected Return Date (Optional)" />
                                    <TextInput id="expected_return_at" v-model="checkoutForm.expected_return_at" type="date" class="mt-1 block w-full" />
                                </div>
                                <PrimaryButton :disabled="checkoutForm.processing || item.quantity_on_hand === 0">Checkout</PrimaryButton>
                            </form>
                        </div>
                    </div>

                    <!-- Adjust Quantity - Only visible to admin+ roles -->
                    <div v-if="canAdjustStock" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="p-6">
                            <h3 class="text-lg font-medium text-gray-900 mb-4">Adjust Quantity</h3>
                            <form @submit.prevent="adjust" class="space-y-4">
                                <div>
                                    <InputLabel for="adjust_amount" value="Adjustment (+ or -)" />
                                    <TextInput id="adjust_amount" v-model="adjustForm.amount" type="number" class="mt-1 block w-full" required />
                                </div>
                                <div>
                                    <InputLabel for="reason" value="Reason" />
                                    <TextInput id="reason" v-model="adjustForm.reason" type="text" class="mt-1 block w-full" required />
                                </div>
                                <PrimaryButton :disabled="adjustForm.processing">Adjust</PrimaryButton>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Active Checkouts -->
                <div v-if="item.active_checkouts && item.active_checkouts.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Active Checkouts</h3>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Checked Out</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expected Return</th>
                                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <tr v-for="checkout in item.active_checkouts" :key="checkout.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ checkout.user.name }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">{{ checkout.quantity }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatDate(checkout.checked_out_at) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            {{ checkout.expected_return_at ? formatDate(checkout.expected_return_at) : '—' }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                            <DangerButton @click="returnCheckout(checkout.id)" class="text-xs">Return</DangerButton>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

