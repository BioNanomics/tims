<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import UrlPatternBuilder from '@/Components/UrlPatternBuilder.vue';
import { ref, computed } from 'vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

interface Vendor {
    id: number;
    name: string;
    customer_service_email: string | null;
    customer_service_phone: string | null;
    sales_email: string | null;
    sales_phone: string | null;
    website: string | null;
    url_product_pattern: string | null;
    is_global: boolean;
}

const props = defineProps<{
    vendor: Vendor;
    locationId?: number | null;
}>();

const page = usePage();
const isSystemAdmin = computed(() => (page.props.auth as any)?.user?.is_admin === true);

const form = useForm({
    name: props.vendor.name,
    customer_service_email: props.vendor.customer_service_email || '',
    customer_service_phone: props.vendor.customer_service_phone || '',
    sales_email: props.vendor.sales_email || '',
    sales_phone: props.vendor.sales_phone || '',
    website: props.vendor.website || '',
    url_product_pattern: props.vendor.url_product_pattern || '',
    is_global: props.vendor.is_global,
});

const confirmingDeletion = ref(false);

const submit = () => {
    // Build URL with location_id query parameter if present
    let url: string = route('vendors.update', props.vendor.id);
    if (props.locationId) {
        url += `?location_id=${props.locationId}`;
    }
    form.patch(url, {
        preserveScroll: true,
    });
};

const deleteVendor = () => {
    form.delete(route('vendors.destroy', props.vendor.id), {
        onSuccess: () => confirmingDeletion.value = false,
    });
};
</script>

<template>
    <Head :title="`Edit ${vendor.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('vendors.show', vendor.id)" aria-label="Back to vendor details" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Edit Vendor</h2>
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
                                    type="text"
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
                                    type="text"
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

                            <!-- URL Product Pattern - Only for system admins editing global vendors -->
                            <div v-if="isSystemAdmin && vendor.is_global" class="border-t pt-6">
                                <h3 class="text-lg font-medium text-gray-900 mb-2">URL Product Pattern</h3>
                                <p class="text-sm text-gray-600 mb-4">
                                    Configure a regex pattern to automatically extract product numbers when users paste URLs from this vendor.
                                </p>
                                <UrlPatternBuilder
                                    v-model="form.url_product_pattern"
                                    :vendor-website="form.website"
                                    :error="form.errors.url_product_pattern"
                                />
                            </div>

                            <div class="flex items-center">
                                <Checkbox
                                    id="is_global"
                                    v-model:checked="form.is_global"
                                />
                                <InputLabel for="is_global" value="Global Vendor" class="ml-2" />
                                <p class="ml-2 text-sm text-gray-600">(Available to all locations)</p>
                            </div>
                            <InputError :message="form.errors.is_global" class="mt-2" />

                            <div class="flex items-center justify-between">
                                <DangerButton @click="confirmingDeletion = true" type="button">
                                    Delete Vendor
                                </DangerButton>
                                <PrimaryButton :disabled="form.processing">
                                    Update Vendor
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <Modal :show="confirmingDeletion" @close="confirmingDeletion = false">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900">
                    Are you sure you want to delete this vendor?
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    This action cannot be undone.
                </p>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton @click="confirmingDeletion = false">
                        Cancel
                    </SecondaryButton>
                    <DangerButton @click="deleteVendor" :disabled="form.processing">
                        Delete Vendor
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

