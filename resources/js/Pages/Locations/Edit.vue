<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { formatPhoneForDisplay, formatPhoneForTel } from '@/Utils/phoneUtils';

interface Location {
    id: number;
    name: string;
    description: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    require_transfer_approval: boolean;
}

interface LocationContact {
    id: number;
    location_id: number;
    name: string;
    role: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
    display_to_trusted: boolean;
}

const props = defineProps<{
    location: Location;
    contacts?: LocationContact[];
    isGlobalAdmin: boolean;
}>();

const form = useForm({
    name: props.location.name,
    description: props.location.description || '',
    contact_email: props.location.contact_email || '',
    contact_phone: props.location.contact_phone || '',
    require_transfer_approval: props.location.require_transfer_approval,
});

const submit = () => {
    form.put(route('locations.update', props.location.id));
};

// State for managing contacts
const editingContact = ref<LocationContact | null>(null);
const addingContact = ref(false);
const contactForm = useForm({
    name: '',
    role: '',
    email: '',
    phone: '',
    notes: '',
    display_to_trusted: false,
});

const startAddContact = () => {
    contactForm.reset();
    addingContact.value = true;
    editingContact.value = null;
};

const startEditContact = (contact: LocationContact) => {
    contactForm.name = contact.name;
    contactForm.role = contact.role || '';
    contactForm.email = contact.email || '';
    contactForm.phone = contact.phone || '';
    contactForm.notes = contact.notes || '';
    contactForm.display_to_trusted = contact.display_to_trusted;
    editingContact.value = contact;
    addingContact.value = false;
};

const saveContact = () => {
    if (editingContact.value) {
        // Update existing contact
        contactForm.put(route('locations.contacts.update', [props.location.id, editingContact.value.id]), {
            preserveScroll: true,
            onSuccess: () => {
                editingContact.value = null;
                contactForm.reset();
            },
        });
    } else {
        // Create new contact
        contactForm.post(route('locations.contacts.store', props.location.id), {
            preserveScroll: true,
            onSuccess: () => {
                addingContact.value = false;
                contactForm.reset();
            },
        });
    }
};

const deleteContact = (contact: LocationContact) => {
    if (confirm(`Are you sure you want to delete ${contact.name}?`)) {
        router.delete(route('locations.contacts.destroy', [props.location.id, contact.id]), {
            preserveScroll: true,
        });
    }
};

const cancelContactEdit = () => {
    editingContact.value = null;
    addingContact.value = false;
    contactForm.reset();
};
</script>

<template>
    <Head :title="`Edit ${location.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <BackButton :href="route('locations.show', location.id)" aria-label="Back to location details" />
                <h2 class="text-xl font-semibold leading-tight text-gray-800">
                    Edit Location
                </h2>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-2xl sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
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
                                type="text"
                                class="mt-1 block w-full"
                            />
                            <InputError :message="form.errors.contact_phone" class="mt-2" />
                        </div>

                        <div>
                            <div class="flex items-center">
                                <input
                                    id="require_transfer_approval"
                                    v-model="form.require_transfer_approval"
                                    type="checkbox"
                                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                                />
                                <label for="require_transfer_approval" class="ml-2 text-sm text-gray-600">
                                    Require transfer approval from the other party
                                </label>
                            </div>
                            <p class="text-xs text-gray-500 mt-1 ml-6">
                                When enabled, trusted transfers involving this location require explicit approval from the non-initiating party. When disabled, transfers auto-approve if neither location requires approval.
                            </p>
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

                <!-- Location Contacts Section -->
                <div class="mt-6 overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-medium text-gray-900">
                                Location Contacts
                                <span class="ml-2 text-sm font-normal text-gray-500">({{ contacts?.length || 0 }} contacts)</span>
                            </h3>
                            <PrimaryButton v-if="!addingContact && !editingContact" @click="startAddContact">
                                Add Contact
                            </PrimaryButton>
                        </div>

                        <!-- Add/Edit Contact Form -->
                        <div v-if="addingContact || editingContact" class="mb-6 p-4 bg-gray-50 rounded-lg">
                            <h4 class="text-md font-medium text-gray-900 mb-4">
                                {{ editingContact ? 'Edit Contact' : 'Add New Contact' }}
                            </h4>
                            <div class="space-y-4">
                                <div>
                                    <InputLabel for="contact_name" value="Name *" />
                                    <TextInput
                                        id="contact_name"
                                        v-model="contactForm.name"
                                        type="text"
                                        class="mt-1 block w-full"
                                        required
                                    />
                                    <div v-if="contactForm.errors.name" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.name }}
                                    </div>
                                </div>

                                <div>
                                    <InputLabel for="contact_role" value="Role (e.g., Manager, Shipping Coordinator)" />
                                    <TextInput
                                        id="contact_role"
                                        v-model="contactForm.role"
                                        type="text"
                                        class="mt-1 block w-full"
                                        placeholder="Manager"
                                    />
                                </div>

                                <div>
                                    <InputLabel for="contact_email" value="Email *" />
                                    <TextInput
                                        id="contact_email"
                                        v-model="contactForm.email"
                                        type="email"
                                        class="mt-1 block w-full"
                                    />
                                    <div v-if="contactForm.errors.email" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.email }}
                                    </div>
                                </div>

                                <div>
                                    <InputLabel for="contact_phone" value="Phone *" />
                                    <TextInput
                                        id="contact_phone"
                                        v-model="contactForm.phone"
                                        type="text"
                                        class="mt-1 block w-full"
                                    />
                                    <div v-if="contactForm.errors.phone" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.phone }}
                                    </div>
                                    <p class="text-sm text-gray-500 mt-1">* Email or Phone is required</p>
                                </div>

                                <div>
                                    <InputLabel for="contact_notes" value="Notes" />
                                    <textarea
                                        id="contact_notes"
                                        v-model="contactForm.notes"
                                        rows="3"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        placeholder="Additional notes about this contact..."
                                    ></textarea>
                                </div>

                                <div class="flex items-center">
                                    <Checkbox
                                        id="display_to_trusted"
                                        v-model:checked="contactForm.display_to_trusted"
                                    />
                                    <label for="display_to_trusted" class="ml-2 text-sm text-gray-600">
                                        Display to trusted locations
                                    </label>
                                </div>
                                <p class="text-xs text-gray-500 ml-6">
                                    When enabled, this contact will be visible to locations that have an approved trust relationship with this location.
                                </p>

                                <div class="flex gap-2">
                                    <PrimaryButton @click="saveContact" :disabled="contactForm.processing">
                                        {{ editingContact ? 'Update Contact' : 'Add Contact' }}
                                    </PrimaryButton>
                                    <SecondaryButton @click="cancelContactEdit">
                                        Cancel
                                    </SecondaryButton>
                                </div>
                            </div>
                        </div>

                        <!-- Contacts List -->
                        <div v-if="!contacts || contacts.length === 0" class="text-sm text-gray-500 italic">
                            No contacts for this location.
                        </div>

                        <div v-else class="space-y-4">
                            <div v-for="contact in contacts" :key="contact.id" class="border-l-4 border-indigo-500 pl-4 py-2 bg-gray-50 rounded">
                                <div class="flex items-start justify-between">
                                    <div class="flex-1">
                                        <div class="font-medium text-gray-900">
                                            {{ contact.name }}
                                            <span v-if="contact.role" class="ml-2 text-sm font-normal text-gray-500">({{ contact.role }})</span>
                                        </div>
                                        <div v-if="contact.email" class="text-sm text-gray-600 mt-1">
                                            <a :href="`mailto:${contact.email}`" class="text-indigo-600 hover:text-indigo-900">{{ contact.email }}</a>
                                        </div>
                                        <div v-if="contact.phone" class="text-sm text-gray-600 mt-1">
                                            <a :href="`tel:${formatPhoneForTel(contact.phone)}`" class="text-indigo-600 hover:text-indigo-900">{{ formatPhoneForDisplay(contact.phone) }}</a>
                                        </div>
                                        <div v-if="contact.notes" class="text-sm text-gray-500 mt-2 italic">
                                            {{ contact.notes }}
                                        </div>
                                        <div v-if="contact.display_to_trusted" class="mt-2">
                                            <span class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800">
                                                Visible to trusted locations
                                            </span>
                                        </div>
                                    </div>
                                    <div class="flex gap-2 ml-4">
                                        <SecondaryButton @click="startEditContact(contact)" class="text-sm">
                                            Edit
                                        </SecondaryButton>
                                        <DangerButton @click="deleteContact(contact)" class="text-sm">
                                            Delete
                                        </DangerButton>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
