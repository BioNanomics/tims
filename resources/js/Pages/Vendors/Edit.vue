<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { ref } from 'vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

interface Vendor {
    id: number;
    name: string;
    contact_name: string | null;
    email: string | null;
    phone: string | null;
    website: string | null;
    is_global: boolean;
}

const props = defineProps<{
    vendor: Vendor;
}>();

const form = useForm({
    name: props.vendor.name,
    contact_name: props.vendor.contact_name || '',
    email: props.vendor.email || '',
    phone: props.vendor.phone || '',
    website: props.vendor.website || '',
    is_global: props.vendor.is_global,
});

const confirmingDeletion = ref(false);

const submit = () => {
    form.patch(route('vendors.update', props.vendor.id));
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
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Edit Vendor</h2>
        </template>
        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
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
                                <InputLabel for="contact_name" value="Contact Name" />
                                <TextInput
                                    id="contact_name"
                                    v-model="form.contact_name"
                                    type="text"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.contact_name" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="email" value="Email" />
                                <TextInput
                                    id="email"
                                    v-model="form.email"
                                    type="email"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.email" class="mt-2" />
                            </div>

                            <div>
                                <InputLabel for="phone" value="Phone" />
                                <TextInput
                                    id="phone"
                                    v-model="form.phone"
                                    type="tel"
                                    class="mt-1 block w-full"
                                />
                                <InputError :message="form.errors.phone" class="mt-2" />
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

