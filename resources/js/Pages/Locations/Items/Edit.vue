<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';

interface Vendor {
    id: number;
    name: string;
    is_global: boolean;
}

interface Category {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    item_number: string;
    sku: string | null;
    price: number;
    quantity_on_hand: number;
    restock_threshold: number;
    consumable: boolean;
    vendor_id: number | null;
    vendor: Vendor | null;
    product_link: string | null;
    notes: string | null;
    storage_location: string | null;
    categories: Category[];
}

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location: Location;
    item: Item;
    vendors: Vendor[];
    categories: Category[];
}>();

const form = useForm({
    name: props.item.name,
    item_number: props.item.item_number,
    sku: props.item.sku || '',
    price: props.item.price,
    quantity_on_hand: props.item.quantity_on_hand,
    restock_threshold: props.item.restock_threshold,
    consumable: props.item.consumable,
    vendor_id: props.item.vendor_id || '' as string | number,
    product_link: props.item.product_link || '',
    notes: props.item.notes || '',
    storage_location: props.item.storage_location || '',
    category_ids: props.item.categories?.map(c => c.id) || [] as number[],
});

const submit = () => {
    form.patch(route('locations.items.update', [props.location.id, props.item.id]));
};

const deleteItem = () => {
    if (confirm('Are you sure you want to delete this item?')) {
        router.delete(route('locations.items.destroy', [props.location.id, props.item.id]));
    }
};
</script>

<template>
    <Head :title="`Edit ${item.name} - ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Link :href="route('locations.items.show', [location.id, item.id])" class="text-gray-500 hover:text-gray-700">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Edit {{ item.name }}</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <form @submit.prevent="submit" class="p-6 space-y-6">
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <InputLabel for="name" value="Name" />
                                <TextInput id="name" v-model="form.name" type="text" class="mt-1 block w-full" required autofocus />
                                <InputError :message="form.errors.name" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="item_number" value="Item Number" />
                                <TextInput id="item_number" v-model="form.item_number" type="text" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.item_number" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="sku" value="SKU (Optional)" />
                                <TextInput id="sku" v-model="form.sku" type="text" class="mt-1 block w-full" />
                                <InputError :message="form.errors.sku" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="price" value="Price" />
                                <TextInput id="price" v-model="form.price" type="number" step="0.01" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.price" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="quantity_on_hand" value="Quantity on Hand" />
                                <TextInput id="quantity_on_hand" v-model="form.quantity_on_hand" type="number" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.quantity_on_hand" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="restock_threshold" value="Restock Threshold" />
                                <TextInput id="restock_threshold" v-model="form.restock_threshold" type="number" class="mt-1 block w-full" required />
                                <InputError :message="form.errors.restock_threshold" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="storage_location" value="Storage Location (Optional)" />
                                <TextInput id="storage_location" v-model="form.storage_location" type="text" class="mt-1 block w-full" />
                                <InputError :message="form.errors.storage_location" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="vendor_id" value="Vendor" />
                                <select
                                    id="vendor_id"
                                    v-model="form.vendor_id"
                                    class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                    required
                                >
                                    <option value="">Select a vendor...</option>
                                    <optgroup v-if="vendors.filter(v => v.is_global).length > 0" label="Global Vendors">
                                        <option v-for="vendor in vendors.filter(v => v.is_global)" :key="vendor.id" :value="vendor.id">
                                            {{ vendor.name }}
                                        </option>
                                    </optgroup>
                                    <optgroup v-if="vendors.filter(v => !v.is_global).length > 0" label="Local Vendors">
                                        <option v-for="vendor in vendors.filter(v => !v.is_global)" :key="vendor.id" :value="vendor.id">
                                            {{ vendor.name }}
                                        </option>
                                    </optgroup>
                                </select>
                                <InputError :message="form.errors.vendor_id" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="product_link" value="Product Link (Optional)" />
                                <TextInput id="product_link" v-model="form.product_link" type="url" class="mt-1 block w-full" />
                                <InputError :message="form.errors.product_link" class="mt-2" />
                            </div>
                        </div>

                        <div v-if="categories.length > 0">
                            <InputLabel value="Categories (Optional)" />
                            <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3">
                                <label v-for="category in categories" :key="category.id" class="flex items-center">
                                    <input
                                        type="checkbox"
                                        :value="category.id"
                                        v-model="form.category_ids"
                                        class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                    />
                                    <span class="ml-2 text-sm text-gray-600">{{ category.name }}</span>
                                </label>
                            </div>
                            <InputError :message="form.errors.category_ids" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="notes" value="Notes (Optional)" />
                            <textarea
                                id="notes"
                                v-model="form.notes"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                rows="3"
                            ></textarea>
                            <InputError :message="form.errors.notes" class="mt-2" />
                        </div>

                        <div class="flex items-center">
                            <Checkbox id="consumable" v-model:checked="form.consumable" />
                            <InputLabel for="consumable" value="Consumable Item" class="ml-2" />
                        </div>

                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-4">
                                <Link :href="route('locations.items.show', [location.id, item.id])">
                                    <SecondaryButton type="button">Cancel</SecondaryButton>
                                </Link>
                                <PrimaryButton :disabled="form.processing">Update Item</PrimaryButton>
                            </div>
                            <DangerButton type="button" @click="deleteItem">Delete</DangerButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

