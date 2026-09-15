<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

export interface HistoryEntry {
    id: number;
    event_type: string;
    quantity_change: number | null;
    notes: string | null;
    created_at: string;
    user: { id: number; name: string } | null;
    metadata?: Record<string, unknown> | null;
    source_type?: string;
    transfer?: { id: number } | null;
}

export interface PaginatedHistory {
    data: HistoryEntry[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

defineProps<{
    history: PaginatedHistory | null;
    formatDate: (d: string) => string;
    formatEventType: (t: string) => string;
    getEventTypeClass: (t: string) => string;
    formatQuantityChange: (q: number | null) => string;
    getQuantityChangeClass: (q: number | null) => string;
    isRowClickable: (e: HistoryEntry) => boolean;
    handleRowClick: (e: HistoryEntry, ev: MouseEvent) => void;
}>();
</script>

<template>
    <div v-if="history" class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Transaction History</h3>

            <div v-if="history.data.length === 0" class="text-sm text-gray-500">
                No transaction history available.
            </div>

            <div v-else>
                <div class="hidden md:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Event</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Notes</th>
                            </tr>
                        </thead>
                        <tbody class="bg-surface divide-y divide-gray-200">
                            <tr
                                v-for="entry in history.data"
                                :key="entry.id"
                                :class="[isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50' : '']"
                                @click="handleRowClick(entry, $event)"
                            >
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    {{ formatDate(entry.created_at) }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span
                                        class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                        :class="getEventTypeClass(entry.event_type)"
                                    >
                                        {{ formatEventType(entry.event_type) }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                    {{ formatQuantityChange(entry.quantity_change) }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                    {{ entry.user?.name || '—' }}
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate" :title="entry.notes || ''">
                                    {{ entry.notes || '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="md:hidden space-y-4">
                    <div
                        v-for="entry in history.data"
                        :key="entry.id"
                        :class="[
                            'bg-surface border border-gray-200 rounded-lg p-4',
                            isRowClickable(entry) ? 'cursor-pointer hover:bg-gray-50' : '',
                        ]"
                        @click="handleRowClick(entry, $event)"
                    >
                        <div class="flex items-start justify-between mb-3">
                            <div>
                                <p class="text-xs text-gray-500">{{ formatDate(entry.created_at) }}</p>
                                <span
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium mt-1"
                                    :class="getEventTypeClass(entry.event_type)"
                                >
                                    {{ formatEventType(entry.event_type) }}
                                </span>
                            </div>
                            <div class="text-right">
                                <span class="text-xs text-gray-500">Quantity</span>
                                <p class="text-sm font-medium" :class="getQuantityChangeClass(entry.quantity_change)">
                                    {{ formatQuantityChange(entry.quantity_change) }}
                                </p>
                            </div>
                        </div>
                        <div class="mb-2">
                            <span class="text-xs text-gray-500">User</span>
                            <p class="text-sm font-medium text-gray-900">{{ entry.user?.name || '—' }}</p>
                        </div>
                        <div v-if="entry.notes">
                            <span class="text-xs text-gray-500">Notes</span>
                            <p class="text-sm text-gray-700 mt-1">{{ entry.notes }}</p>
                        </div>
                    </div>
                </div>

                <div v-if="history.last_page > 1" class="mt-4 flex items-center justify-between border-t border-gray-200 pt-4">
                    <div class="text-sm text-gray-700">
                        Showing {{ (history.current_page - 1) * history.per_page + 1 }} to
                        {{ Math.min(history.current_page * history.per_page, history.total) }} of
                        {{ history.total }} entries
                    </div>
                    <div class="flex gap-1">
                        <template v-for="link in history.links" :key="link.label">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                class="px-3 py-1 text-sm border rounded"
                                :class="link.active ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-surface text-gray-700 border-gray-300 hover:bg-gray-50'"
                                v-html="link.label"
                                preserve-scroll
                            />
                            <span
                                v-else
                                class="px-3 py-1 text-sm border rounded bg-gray-100 text-gray-400 border-gray-200 cursor-not-allowed"
                                v-html="link.label"
                            />
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
