<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { formatDateTime } from '@/Utils/dateUtils';

interface FounderInvitation {
    id: number;
    email: string;
    note: string | null;
    invited_by: string | null;
    created_at: string;
    last_sent_at: string | null;
    expires_at: string;
    expired: boolean;
}

defineProps<{
    invitations: FounderInvitation[];
    expiresAfterDays: number;
}>();

const form = useForm({
    email: '',
    note: '',
});

const submit = () => {
    form.post(route('admin.founder-invitations.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const resend = (invitation: FounderInvitation) => {
    router.post(route('admin.founder-invitations.resend', invitation.id), {}, { preserveScroll: true });
};

const revoke = (invitation: FounderInvitation) => {
    if (confirm(`Revoke the invitation to ${invitation.email}? The link in their email will stop working.`)) {
        router.delete(route('admin.founder-invitations.destroy', invitation.id), { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Invite New Team Founder" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Invite New Team Founder</h2>
                <Link :href="route('admin.global-vendor-requests.index')" class="text-sm text-link hover:text-brand-900">
                    Global Vendor Management →
                </Link>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-1 text-lg font-semibold text-gray-900">Send an invitation</h3>
                        <p class="mb-4 text-sm text-gray-600">
                            For someone new who will set up a new team. They get an email link to create their account,
                            then they set up their team. The link expires after {{ expiresAfterDays }} days.
                            To add someone to an existing team, invite them from that team's members page instead.
                        </p>

                        <form class="max-w-xl space-y-4" @submit.prevent="submit">
                            <div>
                                <InputLabel for="email" value="Email" />
                                <TextInput id="email" v-model="form.email" type="email" class="mt-1 block w-full" required />
                                <InputError class="mt-2" :message="form.errors.email" />
                            </div>
                            <div>
                                <InputLabel for="note" value="Note (optional, included in the email)" />
                                <textarea
                                    id="note"
                                    v-model="form.note"
                                    rows="3"
                                    maxlength="1000"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500"
                                />
                                <InputError class="mt-2" :message="form.errors.note" />
                            </div>
                            <PrimaryButton :disabled="form.processing" class="min-h-[44px]">Send Invitation</PrimaryButton>
                        </form>
                    </div>
                </div>

                <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <h3 class="mb-4 text-lg font-semibold text-gray-900">
                            Pending invitations
                            <span class="ml-2 text-sm font-normal text-gray-500">({{ invitations.length }})</span>
                        </h3>

                        <div v-if="invitations.length === 0" class="py-8 text-center text-gray-500">
                            No pending invitations.
                        </div>

                        <ul v-else class="divide-y divide-gray-200">
                            <li
                                v-for="invitation in invitations"
                                :key="invitation.id"
                                class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div class="min-w-0">
                                    <p class="font-medium text-gray-900">
                                        {{ invitation.email }}
                                        <span
                                            v-if="invitation.expired"
                                            class="ml-2 inline-flex rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800"
                                        >Expired</span>
                                    </p>
                                    <p class="text-sm text-gray-500">
                                        Invited by {{ invitation.invited_by ?? 'unknown' }} ·
                                        last sent {{ formatDateTime(invitation.last_sent_at ?? invitation.created_at) }} ·
                                        {{ invitation.expired ? 'expired' : 'expires' }} {{ formatDateTime(invitation.expires_at) }}
                                    </p>
                                    <p v-if="invitation.note" class="mt-1 text-sm text-gray-700">"{{ invitation.note }}"</p>
                                </div>
                                <div class="flex shrink-0 gap-2">
                                    <SecondaryButton class="min-h-[44px]" @click="resend(invitation)">Resend</SecondaryButton>
                                    <DangerButton class="min-h-[44px]" @click="revoke(invitation)">Revoke</DangerButton>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
