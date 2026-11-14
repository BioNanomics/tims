<script setup lang="ts">
import { onMounted, ref } from 'vue';

const model = defineModel<string | number | null>({ required: true });

const input = ref<HTMLInputElement | null>(null);

onMounted(() => {
    if (input.value?.hasAttribute('autofocus')) {
        input.value?.focus();
    }
});

defineExpose({ focus: () => input.value?.focus() });
</script>

<template>
    <input
        class="rounded-md shadow-sm placeholder-gray-500 focus:border-brand-500 focus:ring-brand-500"
        v-model="model"
        ref="input"
    />
</template>
