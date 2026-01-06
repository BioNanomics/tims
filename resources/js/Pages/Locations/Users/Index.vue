<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PullToRefresh from '@/Components/PullToRefresh.vue';
import { ref, computed } from 'vue';
import QrcodeVue from 'qrcode.vue';

interface User {
    id: number;
    name: string;
    email: string;
    avatar_url: string;
    role: string;
    suspended_at: string | null;
    suspended_by: number | null;
}

interface Location {
    id: number;
    name: string;
}

interface PendingInvitation {
    id: number;
    type: 'email_invitation';
    email: string;
    role: string;
    invited_by: string;
    expires_at: string;
    created_at: string;
}

interface PendingJoinRequest {
    id: number;
    type: 'join_link_request';
    user: {
        id: number;
        name: string;
        email: string;
        avatar_url: string;
    };
    role: string;
    join_token_id: number;
    expires_at: string;
    created_at: string;
}

interface JoinLink {
    id: number;
    token: string;
    url: string;
    default_role: string;
    expires_at: string;
    max_uses: number | null;
    uses_count: number;
    created_by: string;
    created_at: string;
}

interface AuditLog {
    id: number;
    action: string;
    action_description: string;
    target_user: string | null;
    actor_user: string;
    old_value: Record<string, unknown> | null;
    new_value: Record<string, unknown> | null;
    metadata: Record<string, unknown> | null;
    created_at: string;
}

interface Can {
    manageUsers: boolean;
    transferOwnership: boolean;
    suspendMembers: boolean;
    inviteMembers: boolean;
    manageJoinLinks: boolean;
    viewMemberAuditLog: boolean;
}

const props = defineProps<{
    location: Location;
    users: User[];
    pendingInvitations: PendingInvitation[];
    pendingJoinRequests: PendingJoinRequest[];
    joinLinks: JoinLink[];
    auditLogs: AuditLog[];
    availableRoles: Record<string, string>;
    can: Can;
}>();

const activeTab = ref<'members' | 'pending-joins' | 'join-links' | 'audit-log'>('members');

const roleLabels: Record<string, string> = {
    owner: 'Owner',
    co_owner: 'Co-Owner',
    admin: 'Admin',
    inventory_manager: 'Inventory Manager',
    member: 'Member',
};

const roleColors: Record<string, string> = {
    owner: 'bg-purple-100 text-purple-800',
    co_owner: 'bg-blue-100 text-blue-800',
    admin: 'bg-green-100 text-green-800',
    inventory_manager: 'bg-yellow-100 text-yellow-800',
    member: 'bg-gray-100 text-gray-800',
};

// Separate active and suspended users
const activeUsers = computed(() => props.users.filter(u => !u.suspended_at));
const suspendedUsers = computed(() => props.users.filter(u => u.suspended_at));

// Forms
const inviteForm = useForm({
    email: '',
    role: 'member',
    custom_message: '',
});

const joinLinkForm = useForm({
    expires_in_days: 7,
    max_uses: null as number | null,
    default_role: 'member',
});

const transferOwnershipForm = useForm({
    user_id: null as number | null,
});

const showInviteModal = ref(false);
const showJoinLinkModal = ref(false);
const showTransferOwnershipModal = ref(false);
const copiedLinkId = ref<number | null>(null);

// Actions
const removeUser = (userId: number) => {
    if (confirm('Are you sure you want to remove this user from the location?')) {
        router.delete(route('locations.users.destroy', { location: props.location.id, user: userId }));
    }
};

const suspendUser = (userId: number) => {
    if (confirm('Are you sure you want to suspend this user? They will lose access to this location.')) {
        router.post(route('locations.users.suspend', { location: props.location.id, user: userId }));
    }
};

const unsuspendUser = (userId: number) => {
    router.post(route('locations.users.unsuspend', { location: props.location.id, user: userId }));
};

const updateRole = (userId: number, newRole: string) => {
    router.patch(route('locations.users.update', { location: props.location.id, user: userId }), {
        role: newRole,
    });
};

const sendInvitation = () => {
    inviteForm.post(route('locations.invitations.store', props.location.id), {
        onSuccess: () => {
            showInviteModal.value = false;
            inviteForm.reset();
        },
    });
};

const cancelInvitation = (invitationId: number) => {
    if (confirm('Are you sure you want to cancel this invitation?')) {
        router.delete(route('locations.invitations.destroy', { location: props.location.id, invitation: invitationId }));
    }
};

const approveJoinRequest = (requestId: number) => {
    if (confirm('Are you sure you want to approve this join request?')) {
        router.post(route('locations.pending-joins.approve', { location: props.location.id, pendingJoin: requestId }));
    }
};

const rejectJoinRequest = (requestId: number) => {
    if (confirm('Are you sure you want to reject this join request?')) {
        router.post(route('locations.pending-joins.reject', { location: props.location.id, pendingJoin: requestId }));
    }
};

const showGeneratedLinkModal = ref(false);
const generatedLinkUrl = ref('');
const generatedLinkCopied = ref(false);
const qrCodeCopied = ref(false);
const qrCodeRef = ref<InstanceType<typeof QrcodeVue> | null>(null);

const createJoinLink = () => {
    joinLinkForm.post(route('locations.join-links.store', props.location.id), {
        preserveScroll: true,
        onSuccess: (page) => {
            showJoinLinkModal.value = false;
            joinLinkForm.reset();

            // Get the newly created join link (it will be the first one in the list after creation)
            const newLink = props.joinLinks[0];
            if (newLink) {
                generatedLinkUrl.value = newLink.url;
                generatedLinkCopied.value = false;
                qrCodeCopied.value = false;
                showGeneratedLinkModal.value = true;
            }
        },
    });
};

const copyGeneratedLink = () => {
    navigator.clipboard.writeText(generatedLinkUrl.value);
    generatedLinkCopied.value = true;
    setTimeout(() => {
        generatedLinkCopied.value = false;
    }, 2000);
};

const copyQRCode = async () => {
    try {
        // Get the canvas element from the QR code component
        const canvas = document.querySelector('.qr-code-canvas') as HTMLCanvasElement;
        if (!canvas) return;

        // Convert canvas to blob
        canvas.toBlob(async (blob) => {
            if (!blob) return;

            // Copy to clipboard
            await navigator.clipboard.write([
                new ClipboardItem({
                    'image/png': blob
                })
            ]);

            qrCodeCopied.value = true;
            setTimeout(() => {
                qrCodeCopied.value = false;
            }, 2000);
        });
    } catch (error) {
        console.error('Failed to copy QR code:', error);
    }
};

const revokeJoinLink = (tokenId: number) => {
    if (confirm('Are you sure you want to revoke this join link? It will no longer work.')) {
        router.delete(route('locations.join-links.destroy', { location: props.location.id, token: tokenId }));
    }
};

const transferOwnership = () => {
    if (!transferOwnershipForm.user_id) {
        return;
    }

    const selectedUser = props.users.find(u => u.id === transferOwnershipForm.user_id);
    if (!selectedUser) {
        return;
    }

    if (confirm(`Are you sure you want to transfer ownership to ${selectedUser.name}? You will become a Co-Owner.`)) {
        transferOwnershipForm.post(route('locations.transfer-ownership', props.location.id), {
            onSuccess: () => {
                showTransferOwnershipModal.value = false;
                transferOwnershipForm.reset();
            },
        });
    }
};

// Get non-owner members for transfer ownership dropdown
const eligibleMembers = computed(() => props.users.filter(u => u.role !== 'owner'));

const copyToClipboard = async (text: string, linkId: number) => {
    await navigator.clipboard.writeText(text);
    copiedLinkId.value = linkId;
    setTimeout(() => copiedLinkId.value = null, 2000);
};

const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

// Handle pull-to-refresh
const handleRefresh = () => {
    router.reload({ only: ['users', 'joinLinks'] });
};
</script>

<template>
    <Head :title="`${location.name} - Members`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-4">
                    <Link :href="route('locations.show', location.id)" class="text-gray-500 hover:text-gray-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        {{ location.name }} - Members
                    </h2>
                </div>
                <!-- Desktop buttons (hidden on mobile) -->
                <div class="hidden md:flex gap-2">
                    <DangerButton v-if="can.transferOwnership" @click="showTransferOwnershipModal = true">
                        Transfer Ownership
                    </DangerButton>
                    <SecondaryButton v-if="can.manageJoinLinks" @click="showJoinLinkModal = true">
                        Create Join Link
                    </SecondaryButton>
                    <SecondaryButton v-if="can.inviteMembers" @click="showInviteModal = true">
                        Invite by Email
                    </SecondaryButton>
                    <Link v-if="can.manageUsers" :href="route('locations.users.create', location.id)">
                        <PrimaryButton>Add Member</PrimaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <PullToRefresh @refresh="handleRefresh">
            <div class="py-12">
                <div class="mx-auto max-w-6xl sm:px-6 lg:px-8">
                <!-- Mobile Action Buttons (visible only on mobile) -->
                <div class="md:hidden mb-4 px-4 space-y-2">
                    <Link v-if="can.manageUsers" :href="route('locations.users.create', location.id)" class="block">
                        <PrimaryButton class="w-full justify-center min-h-[44px]">Add Member</PrimaryButton>
                    </Link>
                    <SecondaryButton v-if="can.inviteMembers" @click="showInviteModal = true" class="w-full justify-center min-h-[44px]">
                        Invite by Email
                    </SecondaryButton>
                    <SecondaryButton v-if="can.manageJoinLinks" @click="showJoinLinkModal = true" class="w-full justify-center min-h-[44px]">
                        Create Join Link
                    </SecondaryButton>
                    <DangerButton v-if="can.transferOwnership" @click="showTransferOwnershipModal = true" class="w-full justify-center min-h-[44px]">
                        Transfer Ownership
                    </DangerButton>
                </div>

                <!-- Tabs -->
                <!-- Mobile Dropdown (visible only on mobile) -->
                <div class="md:hidden mb-6 px-4">
                    <label for="tab-select" class="sr-only">Select a tab</label>
                    <select
                        id="tab-select"
                        v-model="activeTab"
                        class="block w-full rounded-md border-gray-300 py-3 pl-3 pr-10 text-base focus:border-indigo-500 focus:outline-none focus:ring-indigo-500 min-h-[44px]"
                    >
                        <option value="members">Members ({{ users.length }})</option>
                        <option v-if="can.inviteMembers" value="pending-joins">
                            Pending Joins ({{ pendingInvitations.length + pendingJoinRequests.length }})
                        </option>
                        <option v-if="can.manageJoinLinks" value="join-links">
                            Join Links ({{ joinLinks.length }})
                        </option>
                        <option v-if="can.viewMemberAuditLog" value="audit-log">
                            Audit Log
                        </option>
                    </select>
                </div>

                <!-- Desktop Tabs (hidden on mobile) -->
                <div class="hidden md:block mb-6 border-b border-gray-200">
                    <nav class="-mb-px flex space-x-8">
                        <button
                            @click="activeTab = 'members'"
                            :class="[
                                activeTab === 'members'
                                    ? 'border-indigo-500 text-indigo-600'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                            ]"
                        >
                            Members ({{ users.length }})
                        </button>
                        <button
                            v-if="can.inviteMembers"
                            @click="activeTab = 'pending-joins'"
                            :class="[
                                activeTab === 'pending-joins'
                                    ? 'border-indigo-500 text-indigo-600'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                            ]"
                        >
                            Pending Joins ({{ pendingInvitations.length + pendingJoinRequests.length }})
                        </button>
                        <button
                            v-if="can.manageJoinLinks"
                            @click="activeTab = 'join-links'"
                            :class="[
                                activeTab === 'join-links'
                                    ? 'border-indigo-500 text-indigo-600'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                            ]"
                        >
                            Join Links ({{ joinLinks.length }})
                        </button>
                        <button
                            v-if="can.viewMemberAuditLog"
                            @click="activeTab = 'audit-log'"
                            :class="[
                                activeTab === 'audit-log'
                                    ? 'border-indigo-500 text-indigo-600'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                                'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium'
                            ]"
                        >
                            Audit Log
                        </button>
                    </nav>
                </div>

                <!-- Members Tab -->
                <div v-if="activeTab === 'members'" class="space-y-6">
                    <!-- Active Members -->
                    <div class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="px-4 py-3 border-b border-gray-200 bg-gray-50">
                            <h3 class="text-sm font-medium text-gray-900">Active Members</h3>
                        </div>

                        <!-- Desktop List View (hidden on mobile) -->
                        <ul class="hidden md:block divide-y divide-gray-200">
                            <li v-for="user in activeUsers" :key="user.id" class="p-4 flex items-center justify-between">
                                <div class="flex items-center">
                                    <img :src="user.avatar_url" :alt="user.name" class="h-10 w-10 rounded-full" />
                                    <div class="ml-3">
                                        <p class="text-sm font-medium text-gray-900">{{ user.name }}</p>
                                        <p class="text-sm text-gray-500">{{ user.email }}</p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <!-- Role dropdown for admins -->
                                    <select
                                        v-if="can.manageUsers && user.role !== 'owner'"
                                        :value="user.role"
                                        @change="updateRole(user.id, ($event.target as HTMLSelectElement).value)"
                                        class="text-sm border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    >
                                        <option v-for="(label, value) in availableRoles" :key="value" :value="value">
                                            {{ label }}
                                        </option>
                                    </select>
                                    <span v-else :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                        {{ roleLabels[user.role] }}
                                    </span>
                                    <button
                                        v-if="can.suspendMembers && user.role !== 'owner'"
                                        @click="suspendUser(user.id)"
                                        class="text-yellow-600 hover:text-yellow-800 text-sm"
                                    >
                                        Suspend
                                    </button>
                                    <DangerButton
                                        v-if="can.manageUsers && user.role !== 'owner'"
                                        @click="removeUser(user.id)"
                                        class="text-xs"
                                    >
                                        Remove
                                    </DangerButton>
                                </div>
                            </li>
                            <li v-if="activeUsers.length === 0" class="p-4 text-center text-gray-500">
                                No active members.
                            </li>
                        </ul>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden">
                            <div v-if="activeUsers.length === 0" class="p-4 text-center text-gray-500">
                                No active members.
                            </div>
                            <div v-else class="divide-y divide-gray-200">
                                <div v-for="user in activeUsers" :key="user.id" class="p-4">
                                    <!-- User Info -->
                                    <div class="flex items-center mb-3">
                                        <img :src="user.avatar_url" :alt="user.name" class="h-12 w-12 rounded-full" />
                                        <div class="ml-3 flex-1">
                                            <p class="text-sm font-semibold text-gray-900">{{ user.name }}</p>
                                            <p class="text-sm text-gray-500">{{ user.email }}</p>
                                        </div>
                                    </div>

                                    <!-- Role -->
                                    <div class="mb-3">
                                        <span class="text-gray-500 text-xs">Role</span>
                                        <div class="mt-1">
                                            <select
                                                v-if="can.manageUsers && user.role !== 'owner'"
                                                :value="user.role"
                                                @change="updateRole(user.id, ($event.target as HTMLSelectElement).value)"
                                                class="w-full text-sm border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                            >
                                                <option v-for="(label, value) in availableRoles" :key="value" :value="value">
                                                    {{ label }}
                                                </option>
                                            </select>
                                            <span v-else :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                                {{ roleLabels[user.role] }}
                                            </span>
                                        </div>
                                    </div>

                                    <!-- Actions -->
                                    <div v-if="(can.suspendMembers || can.manageUsers) && user.role !== 'owner'" class="flex flex-col gap-2">
                                        <button
                                            v-if="can.suspendMembers"
                                            @click="suspendUser(user.id)"
                                            class="w-full inline-flex items-center justify-center rounded-md bg-yellow-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-yellow-500 min-h-[44px]"
                                        >
                                            Suspend
                                        </button>
                                        <DangerButton
                                            v-if="can.manageUsers"
                                            @click="removeUser(user.id)"
                                            class="w-full justify-center min-h-[44px]"
                                        >
                                            Remove
                                        </DangerButton>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Suspended Members -->
                    <div v-if="suspendedUsers.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="px-4 py-3 border-b border-gray-200 bg-red-50">
                            <h3 class="text-sm font-medium text-red-800">Suspended Members</h3>
                        </div>

                        <!-- Desktop List View (hidden on mobile) -->
                        <ul class="hidden md:block divide-y divide-gray-200">
                            <li v-for="user in suspendedUsers" :key="user.id" class="p-4 flex items-center justify-between bg-red-50/30">
                                <div class="flex items-center">
                                    <img :src="user.avatar_url" :alt="user.name" class="h-10 w-10 rounded-full opacity-50" />
                                    <div class="ml-3">
                                        <p class="text-sm font-medium text-gray-900">{{ user.name }}</p>
                                        <p class="text-sm text-gray-500">{{ user.email }}</p>
                                        <p class="text-xs text-red-600">Suspended {{ formatDate(user.suspended_at!) }}</p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                        {{ roleLabels[user.role] }}
                                    </span>
                                    <button
                                        v-if="can.suspendMembers"
                                        @click="unsuspendUser(user.id)"
                                        class="text-green-600 hover:text-green-800 text-sm"
                                    >
                                        Unsuspend
                                    </button>
                                    <DangerButton
                                        v-if="can.manageUsers"
                                        @click="removeUser(user.id)"
                                        class="text-xs"
                                    >
                                        Remove
                                    </DangerButton>
                                </div>
                            </li>
                        </ul>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden divide-y divide-gray-200">
                            <div v-for="user in suspendedUsers" :key="user.id" class="p-4 bg-red-50/30">
                                <!-- User Info -->
                                <div class="flex items-center mb-3">
                                    <img :src="user.avatar_url" :alt="user.name" class="h-12 w-12 rounded-full opacity-50" />
                                    <div class="ml-3 flex-1">
                                        <p class="text-sm font-semibold text-gray-900">{{ user.name }}</p>
                                        <p class="text-sm text-gray-500">{{ user.email }}</p>
                                        <p class="text-xs text-red-600 mt-1">Suspended {{ formatDate(user.suspended_at!) }}</p>
                                    </div>
                                </div>

                                <!-- Role -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Role</span>
                                    <div class="mt-1">
                                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[user.role]]">
                                            {{ roleLabels[user.role] }}
                                        </span>
                                    </div>
                                </div>

                                <!-- Actions -->
                                <div class="flex flex-col gap-2">
                                    <button
                                        v-if="can.suspendMembers"
                                        @click="unsuspendUser(user.id)"
                                        class="w-full inline-flex items-center justify-center rounded-md bg-green-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-green-500 min-h-[44px]"
                                    >
                                        Unsuspend
                                    </button>
                                    <DangerButton
                                        v-if="can.manageUsers"
                                        @click="removeUser(user.id)"
                                        class="w-full justify-center min-h-[44px]"
                                    >
                                        Remove
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Pending Joins Tab -->
                <div v-if="activeTab === 'pending-joins'" class="space-y-6">
                    <!-- Pending Join Requests (from join links) -->
                    <div v-if="pendingJoinRequests.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="px-4 py-3 border-b border-gray-200 bg-gray-50">
                            <h3 class="text-sm font-medium text-gray-900">Pending Join Requests</h3>
                        </div>

                        <!-- Desktop List View (hidden on mobile) -->
                        <ul class="hidden md:block divide-y divide-gray-200">
                            <li v-for="request in pendingJoinRequests" :key="request.id" class="p-4">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-3">
                                        <img :src="request.user.avatar_url" :alt="request.user.name" class="h-10 w-10 rounded-full" />
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ request.user.name }}</p>
                                            <p class="text-sm text-gray-500">{{ request.user.email }}</p>
                                            <p class="text-xs text-gray-400">
                                                Requested {{ formatDate(request.created_at) }} · Expires {{ formatDate(request.expires_at) }}
                                            </p>
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[request.role]]">
                                            {{ roleLabels[request.role] }}
                                        </span>
                                        <PrimaryButton @click="approveJoinRequest(request.id)" class="text-xs">
                                            Approve
                                        </PrimaryButton>
                                        <DangerButton @click="rejectJoinRequest(request.id)" class="text-xs">
                                            Reject
                                        </DangerButton>
                                    </div>
                                </div>
                            </li>
                        </ul>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden divide-y divide-gray-200">
                            <div v-for="request in pendingJoinRequests" :key="request.id" class="p-4">
                                <!-- User Info -->
                                <div class="flex items-center mb-3">
                                    <img :src="request.user.avatar_url" :alt="request.user.name" class="h-12 w-12 rounded-full" />
                                    <div class="ml-3 flex-1">
                                        <p class="text-sm font-semibold text-gray-900">{{ request.user.name }}</p>
                                        <p class="text-sm text-gray-500">{{ request.user.email }}</p>
                                    </div>
                                </div>

                                <!-- Request Details -->
                                <div class="mb-3 space-y-1">
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Requested:</span> {{ formatDate(request.created_at) }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Expires:</span> {{ formatDate(request.expires_at) }}
                                    </p>
                                </div>

                                <!-- Role -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Role</span>
                                    <div class="mt-1">
                                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[request.role]]">
                                            {{ roleLabels[request.role] }}
                                        </span>
                                    </div>
                                </div>

                                <!-- Actions -->
                                <div class="flex flex-col gap-2">
                                    <PrimaryButton @click="approveJoinRequest(request.id)" class="w-full justify-center min-h-[44px]">
                                        Approve
                                    </PrimaryButton>
                                    <DangerButton @click="rejectJoinRequest(request.id)" class="w-full justify-center min-h-[44px]">
                                        Reject
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Pending Email Invitations -->
                    <div v-if="pendingInvitations.length > 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="px-4 py-3 border-b border-gray-200 bg-gray-50">
                            <h3 class="text-sm font-medium text-gray-900">Pending Email Invitations</h3>
                        </div>

                        <!-- Desktop List View (hidden on mobile) -->
                        <ul class="hidden md:block divide-y divide-gray-200">
                            <li v-for="invitation in pendingInvitations" :key="invitation.id" class="p-4 flex items-center justify-between">
                                <div>
                                    <p class="text-sm font-medium text-gray-900">{{ invitation.email }}</p>
                                    <p class="text-sm text-gray-500">
                                        Invited by {{ invitation.invited_by }} · Expires {{ formatDate(invitation.expires_at) }}
                                    </p>
                                </div>
                                <div class="flex items-center gap-3">
                                    <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[invitation.role]]">
                                        {{ roleLabels[invitation.role] }}
                                    </span>
                                    <DangerButton @click="cancelInvitation(invitation.id)" class="text-xs">
                                        Cancel
                                    </DangerButton>
                                </div>
                            </li>
                        </ul>

                        <!-- Mobile Card View (visible only on mobile) -->
                        <div class="md:hidden divide-y divide-gray-200">
                            <div v-for="invitation in pendingInvitations" :key="invitation.id" class="p-4">
                                <!-- Email -->
                                <div class="mb-3">
                                    <p class="text-sm font-semibold text-gray-900">{{ invitation.email }}</p>
                                </div>

                                <!-- Invitation Details -->
                                <div class="mb-3 space-y-1">
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Invited by:</span> {{ invitation.invited_by }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Expires:</span> {{ formatDate(invitation.expires_at) }}
                                    </p>
                                </div>

                                <!-- Role -->
                                <div class="mb-3">
                                    <span class="text-gray-500 text-xs">Role</span>
                                    <div class="mt-1">
                                        <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium', roleColors[invitation.role]]">
                                            {{ roleLabels[invitation.role] }}
                                        </span>
                                    </div>
                                </div>

                                <!-- Actions -->
                                <DangerButton @click="cancelInvitation(invitation.id)" class="w-full justify-center min-h-[44px]">
                                    Cancel
                                </DangerButton>
                            </div>
                        </div>
                    </div>

                    <!-- Empty state -->
                    <div v-if="pendingInvitations.length === 0 && pendingJoinRequests.length === 0" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                        <div class="p-8 text-center text-gray-500">
                            No pending joins or invitations.
                        </div>
                    </div>
                </div>

                <!-- Join Links Tab -->
                <div v-if="activeTab === 'join-links'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <!-- Desktop List View (hidden on mobile) -->
                    <ul class="hidden md:block divide-y divide-gray-200">
                        <li v-for="link in joinLinks" :key="link.id" class="p-4">
                            <div class="flex items-center justify-between mb-2">
                                <div>
                                    <p class="text-sm text-gray-500">
                                        Created by {{ link.created_by }} · Expires {{ formatDate(link.expires_at) }}
                                    </p>
                                    <p class="text-sm text-gray-500">
                                        Uses: {{ link.uses_count }}{{ link.max_uses ? ` / ${link.max_uses}` : ' (unlimited)' }}
                                        · Default role: {{ roleLabels[link.default_role] }}
                                    </p>
                                </div>
                                <DangerButton @click="revokeJoinLink(link.id)" class="text-xs">
                                    Revoke
                                </DangerButton>
                            </div>
                            <div class="flex items-center gap-2">
                                <input
                                    type="text"
                                    :value="link.url"
                                    readonly
                                    class="flex-1 text-sm bg-gray-50 border-gray-300 rounded-md"
                                />
                                <SecondaryButton @click="copyToClipboard(link.url, link.id)" class="text-xs">
                                    {{ copiedLinkId === link.id ? 'Copied!' : 'Copy' }}
                                </SecondaryButton>
                            </div>
                        </li>
                        <li v-if="joinLinks.length === 0" class="p-8 text-center text-gray-500">
                            No active join links.
                        </li>
                    </ul>

                    <!-- Mobile Card View (visible only on mobile) -->
                    <div class="md:hidden">
                        <div v-if="joinLinks.length === 0" class="p-8 text-center text-gray-500">
                            No active join links.
                        </div>
                        <div v-else class="divide-y divide-gray-200">
                            <div v-for="link in joinLinks" :key="link.id" class="p-4">
                                <!-- Link Details -->
                                <div class="mb-3 space-y-1">
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Created by:</span> {{ link.created_by }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Expires:</span> {{ formatDate(link.expires_at) }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Uses:</span> {{ link.uses_count }}{{ link.max_uses ? ` / ${link.max_uses}` : ' (unlimited)' }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        <span class="font-medium">Default role:</span> {{ roleLabels[link.default_role] }}
                                    </p>
                                </div>

                                <!-- URL Input -->
                                <div class="mb-3">
                                    <input
                                        type="text"
                                        :value="link.url"
                                        readonly
                                        class="w-full text-sm bg-gray-50 border-gray-300 rounded-md min-h-[44px]"
                                        @click="($event.target as HTMLInputElement).select()"
                                    />
                                </div>

                                <!-- Actions -->
                                <div class="flex flex-col gap-2">
                                    <SecondaryButton @click="copyToClipboard(link.url, link.id)" class="w-full justify-center min-h-[44px]">
                                        {{ copiedLinkId === link.id ? 'Copied!' : 'Copy Link' }}
                                    </SecondaryButton>
                                    <DangerButton @click="revokeJoinLink(link.id)" class="w-full justify-center min-h-[44px]">
                                        Revoke
                                    </DangerButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Audit Log Tab -->
                <div v-if="activeTab === 'audit-log'" class="overflow-hidden bg-white shadow-sm sm:rounded-lg">
                    <!-- Desktop List View (hidden on mobile) -->
                    <ul class="hidden md:block divide-y divide-gray-200">
                        <li v-for="log in auditLogs" :key="log.id" class="p-4">
                            <div class="flex items-start justify-between">
                                <div>
                                    <p class="text-sm font-medium text-gray-900">
                                        {{ log.actor_user }}
                                        <span class="font-normal text-gray-600"> {{ log.action_description.toLowerCase() }}</span>
                                        <span v-if="log.target_user" class="font-medium"> {{ log.target_user }}</span>
                                    </p>
                                    <p v-if="log.old_value?.role && log.new_value?.role" class="text-sm text-gray-500">
                                        {{ roleLabels[log.old_value.role as string] }} → {{ roleLabels[log.new_value.role as string] }}
                                    </p>
                                </div>
                                <span class="text-xs text-gray-400">{{ formatDate(log.created_at) }}</span>
                            </div>
                        </li>
                        <li v-if="auditLogs.length === 0" class="p-8 text-center text-gray-500">
                            No audit log entries.
                        </li>
                    </ul>

                    <!-- Mobile Card View (visible only on mobile) -->
                    <div class="md:hidden">
                        <div v-if="auditLogs.length === 0" class="p-8 text-center text-gray-500">
                            No audit log entries.
                        </div>
                        <div v-else class="divide-y divide-gray-200">
                            <div v-for="log in auditLogs" :key="log.id" class="p-4">
                                <!-- Action Description -->
                                <div class="mb-2">
                                    <p class="text-sm font-medium text-gray-900">
                                        {{ log.actor_user }}
                                        <span class="font-normal text-gray-600"> {{ log.action_description.toLowerCase() }}</span>
                                        <span v-if="log.target_user" class="font-medium"> {{ log.target_user }}</span>
                                    </p>
                                </div>

                                <!-- Role Change (if applicable) -->
                                <div v-if="log.old_value?.role && log.new_value?.role" class="mb-2">
                                    <p class="text-sm text-gray-500">
                                        {{ roleLabels[log.old_value.role as string] }} → {{ roleLabels[log.new_value.role as string] }}
                                    </p>
                                </div>

                                <!-- Timestamp -->
                                <div>
                                    <p class="text-xs text-gray-400">{{ formatDate(log.created_at) }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Invite Modal -->
        <Teleport to="body">
            <div v-if="showInviteModal" class="fixed inset-0 z-50">
                <!-- Backdrop -->
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showInviteModal = false"></div>

                <!-- Modal Content -->
                <div class="fixed inset-0 z-10 overflow-y-auto">
                    <div class="flex min-h-screen items-center justify-center p-4">
                        <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-4 sm:p-6 max-h-[90vh] overflow-y-auto">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">Invite Member by Email</h3>
                        <form @submit.prevent="sendInvitation">
                            <div class="space-y-4">
                                <div>
                                    <InputLabel for="email" value="Email Address" />
                                    <TextInput id="email" v-model="inviteForm.email" type="email" class="mt-1 block w-full min-h-[44px]" required />
                                    <InputError :message="inviteForm.errors.email" class="mt-2" />
                                </div>
                                <div>
                                    <InputLabel for="role" value="Role" />
                                    <select id="role" v-model="inviteForm.role" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm min-h-[44px]">
                                        <option value="admin">Admin</option>
                                        <option value="inventory_manager">Inventory Manager</option>
                                        <option value="member">Member</option>
                                    </select>
                                    <InputError :message="inviteForm.errors.role" class="mt-2" />
                                </div>
                                <div>
                                    <InputLabel for="message" value="Custom Message (optional)" />
                                    <textarea
                                        id="message"
                                        v-model="inviteForm.custom_message"
                                        rows="3"
                                        class="mt-1 block w-full border-gray-300 rounded-md shadow-sm min-h-[88px]"
                                    ></textarea>
                                </div>
                            </div>
                            <div class="mt-6 flex flex-col sm:flex-row justify-end gap-2 sm:gap-3">
                                <SecondaryButton @click="showInviteModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                                <PrimaryButton :disabled="inviteForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Send Invitation</PrimaryButton>
                            </div>
                        </form>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Join Link Modal -->
        <Teleport to="body">
            <div v-if="showJoinLinkModal" class="fixed inset-0 z-50">
                <!-- Backdrop -->
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showJoinLinkModal = false"></div>

                <!-- Modal Content -->
                <div class="fixed inset-0 z-10 overflow-y-auto">
                    <div class="flex min-h-screen items-center justify-center p-4">
                        <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-4 sm:p-6 max-h-[90vh] overflow-y-auto">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Create Join Link</h3>
                    <form @submit.prevent="createJoinLink">
                        <div class="space-y-4">
                            <div>
                                <InputLabel for="expires_in_days" value="Expires In (days)" />
                                <input
                                    id="expires_in_days"
                                    v-model.number="joinLinkForm.expires_in_days"
                                    type="number"
                                    min="1"
                                    max="365"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                    required
                                />
                                <InputError :message="joinLinkForm.errors.expires_in_days" class="mt-2" />
                            </div>
                            <div>
                                <InputLabel for="max_uses" value="Max Uses (leave empty for unlimited)" />
                                <input
                                    id="max_uses"
                                    v-model.number="joinLinkForm.max_uses"
                                    type="number"
                                    min="1"
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                />
                                <InputError :message="joinLinkForm.errors.max_uses" class="mt-2" />
                            </div>
                            <div>
                                <InputLabel for="default_role" value="Default Role" />
                                <select id="default_role" v-model="joinLinkForm.default_role" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm min-h-[44px]">
                                    <option value="admin">Admin</option>
                                    <option value="inventory_manager">Inventory Manager</option>
                                    <option value="member">Member</option>
                                </select>
                                <InputError :message="joinLinkForm.errors.default_role" class="mt-2" />
                            </div>
                        </div>
                        <div class="mt-6 flex flex-col sm:flex-row justify-end gap-2 sm:gap-3">
                            <SecondaryButton @click="showJoinLinkModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">Cancel</SecondaryButton>
                            <PrimaryButton :disabled="joinLinkForm.processing" class="w-full sm:w-auto justify-center min-h-[44px]">Create Link</PrimaryButton>
                        </div>
                    </form>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Generated Link Modal -->
        <Teleport to="body">
            <div v-if="showGeneratedLinkModal" class="fixed inset-0 z-50">
                <!-- Backdrop -->
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showGeneratedLinkModal = false"></div>

                <!-- Modal Content -->
                <div class="fixed inset-0 z-10 overflow-y-auto">
                    <div class="flex min-h-screen items-center justify-center p-4">
                        <div class="bg-white rounded-lg shadow-xl max-w-3xl w-full p-4 sm:p-6 max-h-[90vh] overflow-y-auto">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-medium text-gray-900">Join Link Created!</h3>
                        <button @click="showGeneratedLinkModal = false" class="text-gray-400 hover:text-gray-500 min-h-[44px] min-w-[44px] flex items-center justify-center">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <div class="space-y-4">
                        <p class="text-sm text-gray-600">
                            Your join link has been created successfully. Share this link or QR code with people you want to invite to this location.
                        </p>

                        <!-- Two-column layout for URL and QR Code -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <!-- Left column: URL -->
                            <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                                <label class="block text-xs font-medium text-gray-700 mb-2">Join Link URL</label>
                                <div class="space-y-3">
                                    <input
                                        type="text"
                                        :value="generatedLinkUrl"
                                        readonly
                                        class="w-full text-sm bg-white border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                        @click="($event.target as HTMLInputElement).select()"
                                    />
                                    <PrimaryButton @click="copyGeneratedLink" class="w-full justify-center min-h-[44px]">
                                        <svg v-if="generatedLinkCopied" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        <svg v-else class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                        </svg>
                                        {{ generatedLinkCopied ? 'Copied!' : 'Copy Link' }}
                                    </PrimaryButton>
                                </div>
                            </div>

                            <!-- Right column: QR Code -->
                            <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                                <label class="block text-xs font-medium text-gray-700 mb-2">QR Code</label>
                                <div class="space-y-3">
                                    <div class="flex justify-center bg-white p-4 rounded-lg border border-gray-200">
                                        <QrcodeVue
                                            :value="generatedLinkUrl"
                                            :size="200"
                                            level="H"
                                            render-as="canvas"
                                            class="qr-code-canvas max-w-full h-auto"
                                            ref="qrCodeRef"
                                        />
                                    </div>
                                    <PrimaryButton @click="copyQRCode" class="w-full justify-center min-h-[44px]">
                                        <svg v-if="qrCodeCopied" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                        <svg v-else class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        {{ qrCodeCopied ? 'Copied!' : 'Copy QR Code' }}
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>

                        <div class="bg-blue-50 border border-blue-200 rounded-lg p-4">
                            <div class="flex">
                                <svg class="h-5 w-5 text-blue-400 mr-2 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                                </svg>
                                <div class="text-sm text-blue-700">
                                    <p class="font-medium mb-1">Sharing Options:</p>
                                    <ul class="list-disc list-inside space-y-1">
                                        <li>Copy the URL to share digitally via email, chat, or social media</li>
                                        <li>Copy the QR code to paste into documents, presentations, or printed materials</li>
                                        <li>You can revoke this link anytime from the Join Links tab</li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end">
                        <PrimaryButton @click="showGeneratedLinkModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">Done</PrimaryButton>
                    </div>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Transfer Ownership Modal -->
        <Teleport to="body">
            <div v-if="showTransferOwnershipModal" class="fixed inset-0 z-50">
                <!-- Backdrop -->
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showTransferOwnershipModal = false"></div>

                <!-- Modal Content -->
                <div class="fixed inset-0 z-10 overflow-y-auto">
                    <div class="flex min-h-screen items-center justify-center p-4">
                        <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-4 sm:p-6 max-h-[90vh] overflow-y-auto">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-medium text-gray-900">Transfer Ownership</h3>
                        <button @click="showTransferOwnershipModal = false" class="text-gray-400 hover:text-gray-500 min-h-[44px] min-w-[44px] flex items-center justify-center">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <form @submit.prevent="transferOwnership">
                        <div class="space-y-4">
                            <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                                <div class="flex">
                                    <svg class="h-5 w-5 text-yellow-400 mr-2 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                    </svg>
                                    <div class="text-sm text-yellow-700">
                                        <p class="font-medium mb-1">Warning:</p>
                                        <p>Transferring ownership will make the selected user the new owner and demote you to Co-Owner. This action cannot be undone.</p>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <InputLabel for="new_owner" value="Select New Owner" />
                                <select
                                    id="new_owner"
                                    v-model="transferOwnershipForm.user_id"
                                    class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 min-h-[44px]"
                                    required
                                >
                                    <option :value="null">Select a member...</option>
                                    <option v-for="user in eligibleMembers" :key="user.id" :value="user.id">
                                        {{ user.name }} ({{ roleLabels[user.role] }})
                                    </option>
                                </select>
                                <InputError :message="transferOwnershipForm.errors.user_id" class="mt-2" />
                            </div>
                        </div>

                        <div class="mt-6 flex flex-col sm:flex-row justify-end gap-2 sm:gap-3">
                            <SecondaryButton type="button" @click="showTransferOwnershipModal = false" class="w-full sm:w-auto justify-center min-h-[44px]">
                                Cancel
                            </SecondaryButton>
                            <DangerButton type="submit" :disabled="transferOwnershipForm.processing || !transferOwnershipForm.user_id" class="w-full sm:w-auto justify-center min-h-[44px]">
                                Transfer Ownership
                            </DangerButton>
                        </div>
                    </form>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
        </PullToRefresh>
    </AuthenticatedLayout>
</template>
