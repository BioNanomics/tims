<script setup lang="ts">
import type { Transfer } from '@/types';

defineProps<{
    transfer: Transfer;
    formatDateTimeDisplay: (date: string | null) => string;
}>();
</script>

<template>
    <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Transfer Details</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <dt class="text-sm font-medium text-gray-500">From</dt>
                    <dd class="mt-1 text-sm text-gray-900">{{ transfer.source_location?.name || 'Awaiting pairing' }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">To</dt>
                    <dd class="mt-1 text-sm text-gray-900">{{ transfer.destination_location?.name || 'Awaiting pairing' }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">Initiated</dt>
                    <dd class="mt-1 text-sm">
                        <div class="flex items-center gap-1 text-blue-700">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                            </svg>
                            <span class="font-medium">Created</span>
                        </div>
                        <div class="text-gray-900 mt-1">
                            by {{ transfer.requested_by.name }}
                        </div>
                        <div class="text-gray-500 text-xs mt-0.5">
                            {{ formatDateTimeDisplay(transfer.created_at) }}
                        </div>
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">Transfer Mode</dt>
                    <dd class="mt-1">
                        <span v-if="transfer.is_trusted_transfer" class="inline-flex items-center gap-1 text-sm text-green-700">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                            </svg>
                            Trusted
                        </span>
                        <span v-else class="inline-flex items-center gap-1 text-sm text-amber-700">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
                            </svg>
                            Ad-hoc
                        </span>
                    </dd>
                </div>
                <div v-if="transfer.notes" class="sm:col-span-2">
                    <dt class="text-sm font-medium text-gray-500">Notes</dt>
                    <dd class="mt-1 text-sm text-gray-900">{{ transfer.notes }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">Sender Approval</dt>
                    <dd class="mt-1 text-sm">
                        <template v-if="transfer.sender_approved_at">
                            <div class="flex items-center gap-1 text-green-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                <span class="font-medium">Approved</span>
                            </div>
                            <div class="text-gray-900 mt-1">
                                {{ transfer.sender_approved_by ? `by ${transfer.sender_approved_by.name}` : 'Approved' }}
                            </div>
                            <div class="text-gray-500 text-xs mt-0.5">
                                {{ formatDateTimeDisplay(transfer.sender_approved_at) }}
                            </div>
                        </template>
                        <template v-else>
                            <div class="flex items-center gap-1 text-amber-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span>Awaiting sender approval</span>
                            </div>
                        </template>
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">Receiver Approval</dt>
                    <dd class="mt-1 text-sm">
                        <template v-if="transfer.receiver_approved_at">
                            <div class="flex items-center gap-1 text-green-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                <span class="font-medium">Approved</span>
                            </div>
                            <div class="text-gray-900 mt-1">
                                {{ transfer.receiver_approved_by ? `by ${transfer.receiver_approved_by.name}` : 'Approved' }}
                            </div>
                            <div class="text-gray-500 text-xs mt-0.5">
                                {{ formatDateTimeDisplay(transfer.receiver_approved_at) }}
                            </div>
                        </template>
                        <template v-else>
                            <div class="flex items-center gap-1 text-amber-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span>Awaiting receiver approval</span>
                            </div>
                        </template>
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500">Completion Status</dt>
                    <dd class="mt-1 text-sm">
                        <template v-if="transfer.completed_at">
                            <div class="flex items-center gap-1 text-green-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span class="font-medium">Completed</span>
                            </div>
                            <div class="text-gray-500 text-xs mt-0.5">
                                {{ formatDateTimeDisplay(transfer.completed_at) }}
                            </div>
                        </template>
                        <template v-else>
                            <div class="text-gray-900">
                                {{ transfer.status.charAt(0).toUpperCase() + transfer.status.slice(1) }}
                            </div>
                        </template>
                    </dd>
                </div>
            </dl>
        </div>
    </div>
</template>
