<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import BackButton from '@/Components/BackButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { ref, computed } from 'vue';
import { formatPhoneForDisplay, formatPhoneForTel } from '@/Utils/phoneUtils';
import { formatCurrency } from '@/Utils/currencyUtils';

interface Location {
    id: number;
    name: string;
}

interface Item {
    id: number;
    name: string;
    price: number;
    quantity_on_hand: number;
    location: Location;
    pivot?: {
        item_number: string | null;
        product_link: string | null;
    };
}

interface Vendor {
    id: number;
    name: string;
    customer_service_email: string | null;
    customer_service_phone: string | null;
    sales_email: string | null;
    sales_phone: string | null;
    website: string | null;
    is_global: boolean;
    location: Location | null;
    global_approval_status: 'pending' | 'approved' | 'rejected' | null;
    global_approval_notes: string | null;
}

interface VendorContact {
    id: number;
    location_id: number;
    vendor_id: number;
    contact_name: string;
    contact_role: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    notes: string | null;
}

interface LocationVendorNote {
    id: number;
    location_id: number;
    vendor_id: number;
    notes: string | null;
}

const props = defineProps<{
    vendor: Vendor;
    items: Item[];
    locationNote?: LocationVendorNote | null;
    locationContacts?: VendorContact[];
    locationId?: number | null;
    can?: {
        edit: boolean;
        viewPrivateData: boolean;
    };
}>();

// State for editing notes
const editingNotes = ref(false);
const notesForm = useForm({
    notes: props.locationNote?.notes || '',
});

const saveNotes = () => {
    notesForm.post(route('locations.vendors.notes.store', [props.locationId, props.vendor.id]), {
        preserveScroll: true,
        onSuccess: () => {
            editingNotes.value = false;
        },
    });
};

const deleteNotes = () => {
    if (confirm('Are you sure you want to delete these notes?')) {
        router.delete(route('locations.vendors.notes.destroy', [props.locationId, props.vendor.id]), {
            preserveScroll: true,
        });
    }
};

// State for managing contacts
const editingContact = ref<VendorContact | null>(null);
const addingContact = ref(false);
const contactForm = useForm({
    contact_name: '',
    contact_role: '',
    contact_email: '',
    contact_phone: '',
    notes: '',
});

const startAddContact = () => {
    contactForm.reset();
    addingContact.value = true;
    editingContact.value = null;
};

const startEditContact = (contact: VendorContact) => {
    contactForm.contact_name = contact.contact_name;
    contactForm.contact_role = contact.contact_role || '';
    contactForm.contact_email = contact.contact_email || '';
    contactForm.contact_phone = contact.contact_phone || '';
    contactForm.notes = contact.notes || '';
    editingContact.value = contact;
    addingContact.value = false;
};

const saveContact = () => {
    if (editingContact.value) {
        // Update existing contact
        contactForm.put(route('locations.vendors.contacts.update', [props.locationId, props.vendor.id, editingContact.value.id]), {
            preserveScroll: true,
            onSuccess: () => {
                editingContact.value = null;
                contactForm.reset();
            },
        });
    } else {
        // Create new contact
        contactForm.post(route('locations.vendors.contacts.store', [props.locationId, props.vendor.id]), {
            preserveScroll: true,
            onSuccess: () => {
                addingContact.value = false;
                contactForm.reset();
            },
        });
    }
};

const deleteContact = (contact: VendorContact) => {
    if (confirm(`Are you sure you want to delete ${contact.contact_name}?`)) {
        router.delete(route('locations.vendors.contacts.destroy', [props.locationId, props.vendor.id, contact.id]), {
            preserveScroll: true,
        });
    }
};

const cancelContactEdit = () => {
    editingContact.value = null;
    addingContact.value = false;
    contactForm.reset();
};

// Computed property to check if there's any vendor information data
const hasVendorInformation = computed(() => {
    return !!(
        props.vendor.customer_service_email ||
        props.vendor.customer_service_phone ||
        props.vendor.sales_email ||
        props.vendor.sales_phone ||
        props.vendor.website
    );
});
</script>

<template>
    <Head :title="vendor.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <BackButton
                        :href="locationId ? route('locations.vendors.index', locationId) : route('vendors.index')"
                        :aria-label="locationId ? 'Back to location vendors' : 'Back to vendors'"
                    />
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ vendor.name }}
                        <span v-if="vendor.is_global" class="ml-2 text-sm font-normal text-gray-500">(Global)</span>
                        <span v-else class="ml-2 text-sm font-normal text-gray-500">({{ vendor.location?.name }})</span>
                        <!-- Global approval status badges -->
                        <span
                            v-if="vendor.global_approval_status === 'pending'"
                            class="ml-2 inline-flex items-center rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800"
                        >
                            Pending Global Approval
                        </span>
                        <span
                            v-else-if="vendor.global_approval_status === 'rejected'"
                            class="ml-2 inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-800"
                        >
                            Global Request Rejected
                        </span>
                        <span
                            v-else-if="vendor.is_global"
                            class="ml-2 inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800"
                        >
                            Global Vendor
                        </span>
                    </h2>
                </div>
                <Link v-if="can?.edit" :href="route('vendors.edit', { vendor: vendor.id, location_id: locationId })">
                    <PrimaryButton>Edit</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 space-y-6">
                <!-- Global Approval Status Alert -->
                <div
                    v-if="vendor.global_approval_status === 'pending'"
                    class="rounded-md bg-amber-50 p-4"
                >
                    <div class="flex">
                        <div class="flex-shrink-0">
                            <svg class="h-5 w-5 text-amber-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                            </svg>
                        </div>
                        <div class="ml-3">
                            <h3 class="text-sm font-medium text-amber-800">Pending Global Approval</h3>
                            <p class="mt-2 text-sm text-amber-700">
                                This vendor has been submitted for global vendor status. A system administrator will review your request.
                            </p>
                        </div>
                    </div>
                </div>

                <div
                    v-if="vendor.global_approval_status === 'rejected'"
                    class="rounded-md bg-red-50 p-4"
                >
                    <div class="flex">
                        <div class="flex-shrink-0">
                            <svg class="h-5 w-5 text-red-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd" />
                            </svg>
                        </div>
                        <div class="ml-3">
                            <h3 class="text-sm font-medium text-red-800">Global Request Rejected</h3>
                            <p class="mt-2 text-sm text-red-700">
                                Your request for this vendor to become a global vendor was rejected.
                                <span v-if="vendor.global_approval_notes" class="block mt-1">
                                    <strong>Reason:</strong> {{ vendor.global_approval_notes }}
                                </span>
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Vendor Details -->
                <div v-if="hasVendorInformation" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Global Vendor Information</h3>
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div v-if="vendor.customer_service_email">
                                <dt class="text-sm font-medium text-gray-500">Customer Service Email</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="`mailto:${vendor.customer_service_email}`" class="text-indigo-600 hover:text-indigo-900">{{ vendor.customer_service_email }}</a>
                                </dd>
                            </div>
                            <div v-if="vendor.customer_service_phone">
                                <dt class="text-sm font-medium text-gray-500">Customer Service Phone</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="`tel:${formatPhoneForTel(vendor.customer_service_phone)}`" class="text-indigo-600 hover:text-indigo-900">{{ formatPhoneForDisplay(vendor.customer_service_phone) }}</a>
                                </dd>
                            </div>
                            <div v-if="vendor.sales_email">
                                <dt class="text-sm font-medium text-gray-500">Sales Email</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="`mailto:${vendor.sales_email}`" class="text-indigo-600 hover:text-indigo-900">{{ vendor.sales_email }}</a>
                                </dd>
                            </div>
                            <div v-if="vendor.sales_phone">
                                <dt class="text-sm font-medium text-gray-500">Sales Phone</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="`tel:${formatPhoneForTel(vendor.sales_phone)}`" class="text-indigo-600 hover:text-indigo-900">{{ formatPhoneForDisplay(vendor.sales_phone) }}</a>
                                </dd>
                            </div>
                            <div v-if="vendor.website">
                                <dt class="text-sm font-medium text-gray-500">Website</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="vendor.website" target="_blank" class="text-indigo-600 hover:text-indigo-900">{{ vendor.website }}</a>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Location-Specific Notes (only shown when viewing from location context with proper authorization) -->
                <div v-if="locationId && can?.viewPrivateData" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-medium text-gray-900">Location Notes (Private)</h3>
                            <div class="flex gap-2">
                                <SecondaryButton v-if="!editingNotes && locationNote?.notes" @click="deleteNotes" class="text-red-600">
                                    Delete
                                </SecondaryButton>
                                <PrimaryButton v-if="!editingNotes" @click="editingNotes = true; notesForm.notes = locationNote?.notes || ''">
                                    {{ locationNote?.notes ? 'Edit' : 'Add Notes' }}
                                </PrimaryButton>
                            </div>
                        </div>

                        <!-- View mode -->
                        <div v-if="!editingNotes">
                            <div v-if="locationNote?.notes" class="text-sm text-gray-700 whitespace-pre-wrap">
                                {{ locationNote?.notes }}
                            </div>
                            <div v-else class="text-sm text-gray-500 italic">
                                No location-specific notes for this vendor.
                            </div>
                        </div>

                        <!-- Edit mode -->
                        <div v-else>
                            <textarea
                                v-model="notesForm.notes"
                                rows="4"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                placeholder="Enter notes about this vendor for your location..."
                            ></textarea>
                            <div class="mt-4 flex gap-2">
                                <PrimaryButton @click="saveNotes" :disabled="notesForm.processing">
                                    Save
                                </PrimaryButton>
                                <SecondaryButton @click="editingNotes = false">
                                    Cancel
                                </SecondaryButton>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Location-Specific Contacts (only shown when viewing from location context with proper authorization) -->
                <div v-if="locationId && can?.viewPrivateData" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-lg font-medium text-gray-900">
                                    Location Contacts (Private)
                                    <span class="hidden md:inline ml-2 text-sm font-normal text-gray-500">({{ locationContacts?.length || 0 }} {{ (locationContacts?.length || 0) === 1 ? 'contact' : 'contacts' }})</span>
                                </h3>
                                <p class="md:hidden text-sm font-normal text-gray-500 mt-1">({{ locationContacts?.length || 0 }} {{ (locationContacts?.length || 0) === 1 ? 'contact' : 'contacts' }})</p>
                            </div>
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
                                    <InputLabel for="contact_name" value="Contact Name *" />
                                    <TextInput
                                        id="contact_name"
                                        v-model="contactForm.contact_name"
                                        type="text"
                                        class="mt-1 block w-full"
                                        required
                                    />
                                    <div v-if="contactForm.errors.contact_name" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.contact_name }}
                                    </div>
                                </div>

                                <div>
                                    <InputLabel for="contact_role" value="Role (e.g., Sales Rep, Account Manager)" />
                                    <TextInput
                                        id="contact_role"
                                        v-model="contactForm.contact_role"
                                        type="text"
                                        class="mt-1 block w-full"
                                        placeholder="Sales Representative"
                                    />
                                </div>

                                <div>
                                    <InputLabel for="contact_email" value="Email *" />
                                    <TextInput
                                        id="contact_email"
                                        v-model="contactForm.contact_email"
                                        type="email"
                                        class="mt-1 block w-full"
                                    />
                                    <div v-if="contactForm.errors.contact_email" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.contact_email }}
                                    </div>
                                </div>

                                <div>
                                    <InputLabel for="contact_phone" value="Phone *" />
                                    <TextInput
                                        id="contact_phone"
                                        v-model="contactForm.contact_phone"
                                        type="text"
                                        class="mt-1 block w-full"
                                    />
                                    <div v-if="contactForm.errors.contact_phone" class="text-sm text-red-600 mt-1">
                                        {{ contactForm.errors.contact_phone }}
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
                        <div v-if="!locationContacts || locationContacts?.length === 0" class="text-sm text-gray-500 italic">
                            No location-specific contacts for this vendor.
                        </div>

                        <div v-else class="space-y-4">
                            <div v-for="contact in locationContacts" :key="contact.id" class="border-l-4 border-indigo-500 pl-4 py-2 bg-gray-50 rounded">
                                <div class="flex items-start justify-between">
                                    <div class="flex-1">
                                        <div class="font-medium text-gray-900">
                                            {{ contact.contact_name }}
                                            <span v-if="contact.contact_role" class="ml-2 text-sm font-normal text-gray-500">({{ contact.contact_role }})</span>
                                        </div>
                                        <div v-if="contact.contact_email" class="text-sm text-gray-600 mt-1">
                                            <a :href="`mailto:${contact.contact_email}`" class="text-indigo-600 hover:text-indigo-900">{{ contact.contact_email }}</a>
                                        </div>
                                        <div v-if="contact.contact_phone" class="text-sm text-gray-600 mt-1">
                                            <a :href="`tel:${formatPhoneForTel(contact.contact_phone)}`" class="text-indigo-600 hover:text-indigo-900">{{ formatPhoneForDisplay(contact.contact_phone) }}</a>
                                        </div>
                                        <div v-if="contact.notes" class="text-sm text-gray-500 mt-2 italic">
                                            {{ contact.notes }}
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

                <!-- Items from this Vendor -->
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">
                            Items from {{ vendor.name }}
                            <span class="ml-2 text-sm font-normal text-gray-500">({{ items.length }} items)</span>
                        </h3>

                        <div v-if="items.length === 0" class="text-gray-500 text-sm">
                            No items found from this vendor.
                        </div>

                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item #</th>
                                        <th class="hidden md:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Location</th>
                                        <th class="hidden md:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                                        <th class="hidden md:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Qty</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-surface divide-y divide-gray-200">
                                    <tr v-for="item in items" :key="item.id">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            <Link :href="route('locations.items.show', [item.location.id, item.id])" class="text-indigo-600 hover:text-indigo-900">
                                                {{ item.name }}
                                            </Link>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.pivot?.item_number || '—' }}</td>
                                        <td class="hidden md:table-cell px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <Link :href="route('locations.show', item.location.id)" class="text-indigo-600 hover:text-indigo-900">
                                                {{ item.location.name }}
                                            </Link>
                                        </td>
                                        <td class="hidden md:table-cell px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ formatCurrency(item.price) }}</td>
                                        <td class="hidden md:table-cell px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.quantity_on_hand }}</td>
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

