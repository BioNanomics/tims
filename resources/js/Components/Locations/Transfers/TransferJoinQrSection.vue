<script setup lang="ts">
import QrcodeVue from 'qrcode.vue';
import type { Transfer } from '@/types';

defineProps<{
    transfer: Transfer;
}>();

const emit = defineEmits<{
    copyLink: [];
}>();
</script>

<template>
    <div class="overflow-hidden bg-surface shadow-sm sm:rounded-lg">
        <div class="p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Share Transfer</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="flex flex-col items-center">
                    <p class="text-sm text-gray-600 mb-4 text-center">Scan this QR code to join the transfer:</p>
                    <div class="theme-static-light bg-surface p-4 rounded-lg border-2 border-gray-200">
                        <QrcodeVue
                            v-if="transfer.join_url"
                            :value="transfer.join_url"
                            :size="200"
                            level="M"
                        />
                    </div>
                </div>
                <div class="flex flex-col justify-center">
                    <p class="text-sm text-gray-600 mb-2">Or share this link:</p>
                    <div class="flex items-center gap-2 mb-4">
                        <input
                            type="text"
                            :value="transfer.join_url"
                            readonly
                            class="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm bg-gray-50"
                        />
                        <button
                            type="button"
                            class="px-4 py-2 bg-brand-600 text-white text-sm rounded-md hover:bg-brand-700 dark:hover:bg-brand-600"
                            @click="emit('copyLink')"
                        >
                            Copy
                        </button>
                    </div>
                    <p v-if="transfer.join_token_expires_at && new Date(transfer.join_token_expires_at) >= new Date()" class="text-xs text-gray-500">
                        Link expires: {{ new Date(transfer.join_token_expires_at).toLocaleString() }}
                    </p>
                    <p v-else class="text-xs text-red-500">
                        Link has expired
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>
