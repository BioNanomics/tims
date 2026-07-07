<script setup lang="ts">
type TabId = 'members' | 'pending-joins' | 'join-links' | 'audit-log';

defineProps<{
    usersLength: number;
    pendingJoinsCount: number;
    joinLinksLength: number;
    can: {
        inviteMembers: boolean;
        manageJoinLinks: boolean;
        viewMemberAuditLog: boolean;
    };
}>();

const activeTab = defineModel<TabId>('activeTab', { required: true });
</script>

<template>
    <div class="md:hidden mb-6 px-4">
        <label for="tab-select" class="sr-only">Select a tab</label>
        <select
            id="tab-select"
            v-model="activeTab"
            class="block w-full rounded-md border-gray-300 py-3 pl-3 pr-10 text-base focus:border-indigo-500 focus:outline-none focus:ring-indigo-500 min-h-[44px]"
        >
            <option value="members">Members ({{ usersLength }})</option>
            <option v-if="can.inviteMembers" value="pending-joins">
                Pending Joins ({{ pendingJoinsCount }})
            </option>
            <option v-if="can.manageJoinLinks" value="join-links">
                Join Links ({{ joinLinksLength }})
            </option>
            <option v-if="can.viewMemberAuditLog" value="audit-log">
                Audit Log
            </option>
        </select>
    </div>

    <div class="hidden md:block mb-6 border-b border-gray-200">
        <nav class="-mb-px flex space-x-8">
            <button
                type="button"
                @click="activeTab = 'members'"
                :class="[
                    activeTab === 'members'
                        ? 'border-indigo-500 text-indigo-600'
                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                    'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium',
                ]"
            >
                Members ({{ usersLength }})
            </button>
            <button
                v-if="can.inviteMembers"
                type="button"
                @click="activeTab = 'pending-joins'"
                :class="[
                    activeTab === 'pending-joins'
                        ? 'border-indigo-500 text-indigo-600'
                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                    'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium',
                ]"
            >
                Pending Joins ({{ pendingJoinsCount }})
            </button>
            <button
                v-if="can.manageJoinLinks"
                type="button"
                @click="activeTab = 'join-links'"
                :class="[
                    activeTab === 'join-links'
                        ? 'border-indigo-500 text-indigo-600'
                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                    'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium',
                ]"
            >
                Join Links ({{ joinLinksLength }})
            </button>
            <button
                v-if="can.viewMemberAuditLog"
                type="button"
                @click="activeTab = 'audit-log'"
                :class="[
                    activeTab === 'audit-log'
                        ? 'border-indigo-500 text-indigo-600'
                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700',
                    'whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium',
                ]"
            >
                Audit Log
            </button>
        </nav>
    </div>
</template>
