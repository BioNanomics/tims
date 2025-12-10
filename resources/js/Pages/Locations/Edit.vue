<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';

interface Location {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    charge_for_transfers: boolean;
    is_supplier: boolean;
}

const props = defineProps<{
    location: Location;
    isGlobalAdmin: boolean;
}>();

const form = useForm({
    name: props.location.name,
    description: props.location.description || '',
    contact_email: props.location.contact_email || '',
    contact_phone: props.location.contact_phone || '',
    charge_for_transfers: props.location.charge_for_transfers,
    is_supplier: props.location.is_supplier,
});

const submit = () => {
    form.put(route('locations.update', props.location.id));
};
</script>

<template>
    <Head :title="`Edit ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Edit Location
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <form @submit.prevent="submit" class="p-6 space-y-6">
                        <div>
                            <InputLabel for="name" value="Name" />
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
                            <InputLabel for="description" value="Description" />
                            <textarea
                                id="description"
                                v-model="form.description"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                rows="3"
                            />
                            <InputError :message="form.errors.description" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="contact_email" value="Contact Email" />
                            <TextInput
                                id="contact_email"
                                v-model="form.contact_email"
                                type="email"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="form.errors.contact_email" class="mt-2" />
                        </div>

                        <div>
                            <InputLabel for="contact_phone" value="Contact Phone" />
                            <TextInput
                                id="contact_phone"
                                v-model="form.contact_phone"
                                type="tel"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="form.errors.contact_phone" class="mt-2" />
                        </div>

                        <div class="flex items-center">
                            <input
                                id="charge_for_transfers"
                                v-model="form.charge_for_transfers"
                                type="checkbox"
                                class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                            />
                            <label for="charge_for_transfers" class="ml-2 text-sm text-gray-600">
                                Charge for transfers (deduct from trust account balance)
                            </label>
                        </div>

                        <!-- Supplier toggle - only visible to global admins -->
                        <div v-if="isGlobalAdmin" class="flex items-center">
                            <input
                                id="is_supplier"
                                v-model="form.is_supplier"
                                type="checkbox"
                                class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                            />
                            <label for="is_supplier" class="ml-2 text-sm text-gray-600">
                                Supplier location (does not accumulate balance - absorbs payments)
                            </label>
                        </div>

                        <div class="flex items-center justify-end gap-4">
                            <Link
                                :href="route('locations.show', location.id)"
                                class="text-sm text-gray-600 hover:text-gray-900"
                            >
                                Cancel
                            </Link>
                            <PrimaryButton :disabled="form.processing">
                                Save Changes
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

