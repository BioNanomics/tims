<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';

interface Location {
    id: number;
    name: string;
}

const props = defineProps<{
    location?: Location | null;
    isSystemAdmin?: boolean;
    existingVendorId?: number | null;
}>();

const form = useForm({
    name: '',
    customer_service_email: '',
    customer_service_phone: '',
    sales_email: '',
    sales_phone: '',
    website: '',
    is_global: true,  // Default to requesting global status
    location_id: props.location?.id ?? null,
});

const submit = () => {
    form.post(route('vendors.store'));
};
</script>

<template>
    <Head title="Create Vendor" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Create Vendor
                    <span v-if="location" class="text-gray-500 font-normal">
                        for {{ location.name }}
                    </span>
                </h2>
                <Link v-if="location" :href="route('locations.vendors.index', location.id)">
                    <SecondaryButton>Cancel</SecondaryButton>
                </Link>
            </div>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <form @submit.prevent="submit" class="space-y-6">
                            <div>
                                <InputLabel for="name" value="Name *" />
                                <TextInput
                                    id="name"
                                    v-model="form.name"
                                    type="text"
                                    class="mt-1 block w-full"
                                    required
                                    autofocus
                                />
                                <InputError :message="form.errors.name" class="mt-2" />

                                <!-- Show link to existing vendor if duplicate detected -->
                                <div v-if="form.errors.name && existingVendorId" class="mt-2 p-3 bg-blue-50 border border-blue-200 rounded-md">
                                    <p class="text-sm text-blue-800">
                                        <Link
                                            :href="route('vendors.show', existingVendorId)"
                                            class="font-medium underline hover:text-blue-900"
                                        >
                                            View the existing global vendor
                                        </Link>
                                    </p>
                                </div>
                            </div>

                            <div>
                                <InputLabel for="customer_service_email" value="Customer Service Email" />
                                <TextInput
                                    id="customer_service_email"
                                    v-model="form.customer_service_email"
                                    type="email"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.customer_service_email" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="customer_service_phone" value="Customer Service Phone" />
                                <TextInput
                                    id="customer_service_phone"
                                    v-model="form.customer_service_phone"
                                    type="tel"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.customer_service_phone" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="sales_email" value="Sales Email" />
                                <TextInput
                                    id="sales_email"
                                    v-model="form.sales_email"
                                    type="email"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.sales_email" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="sales_phone" value="Sales Phone" />
                                <TextInput
                                    id="sales_phone"
                                    v-model="form.sales_phone"
                                    type="tel"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.sales_phone" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="website" value="Website" />
                                <TextInput
                                    id="website"
                                    v-model="form.website"
                                    type="url"
                                    class="mt-1 block w-full"
                                    placeholder="https://example.com"
                                />
                                <InputError :message="form.errors.website" class="mt-2" />
                            </div>

                            <!-- Global vendor option -->
                            <div class="rounded-lg border border-gray-200 p-4">
                                <div class="flex items-start">
                                    <Checkbox
                                        id="is_global"
                                        v-model:checked="form.is_global"
                                    />
                                    <div class="ml-3">
                                        <InputLabel for="is_global" class="font-medium">
                                            {{ isSystemAdmin ? 'Create as Global Vendor' : 'Request Global Vendor Status' }}
                                        </InputLabel>
                                        <p class="text-sm text-gray-600 mt-1">
                                            <template v-if="isSystemAdmin">
                                                Global vendors are available to all locations in the system.
                                            </template>
                                            <template v-else>
                                                Request this vendor to be available to all locations. A system administrator will review your request.
                                                <span class="block mt-1 text-amber-600">
                                                    The vendor will be created as a local vendor until approved.
                                                </span>
                                            </template>
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <InputError :message="form.errors.is_global" class="mt-2" />
                            <InputError :message="form.errors.location_id" class="mt-2" />

                            <div class="flex items-center justify-end gap-4">
                                <PrimaryButton :disabled="form.processing">
                                    {{ form.is_global && !isSystemAdmin ? 'Create & Request Global Status' : 'Create Vendor' }}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

