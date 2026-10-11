<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(defineProps<{
    password: string;
    showRequirements?: boolean;
}>(), {
    showRequirements: true
});

// Individual requirement checks
const hasMinLength = computed(() => props.password.length >= 8);
const hasUppercase = computed(() => /[A-Z]/.test(props.password));
const hasLowercase = computed(() => /[a-z]/.test(props.password));
const hasNumber = computed(() => /[0-9]/.test(props.password));
const hasSpecialChar = computed(() => /[!@#$%^&*()_+\-=\[\]{}|;:,.<>?]/.test(props.password));

// Overall validation status
const allRequirementsMet = computed(() => 
    hasMinLength.value && 
    hasUppercase.value && 
    hasLowercase.value && 
    hasNumber.value && 
    hasSpecialChar.value
);

// Show requirements unless explicitly disabled
const shouldShow = computed(() => props.showRequirements);
</script>

<template>
    <div v-if="shouldShow" class="mt-3 space-y-2">
        <p class="text-sm font-medium text-gray-700">
            Password Requirements:
        </p>
        <ul class="space-y-1.5 text-sm">
            <li :class="hasMinLength ? 'text-green-700' : 'text-red-700'" class="flex items-center gap-2">
                <span class="font-bold">{{ hasMinLength ? '✓' : '✗' }}</span>
                <span>At least 8 characters</span>
            </li>
            <li :class="hasUppercase ? 'text-green-700' : 'text-red-700'" class="flex items-center gap-2">
                <span class="font-bold">{{ hasUppercase ? '✓' : '✗' }}</span>
                <span>At least one uppercase letter (A-Z)</span>
            </li>
            <li :class="hasLowercase ? 'text-green-700' : 'text-red-700'" class="flex items-center gap-2">
                <span class="font-bold">{{ hasLowercase ? '✓' : '✗' }}</span>
                <span>At least one lowercase letter (a-z)</span>
            </li>
            <li :class="hasNumber ? 'text-green-700' : 'text-red-700'" class="flex items-center gap-2">
                <span class="font-bold">{{ hasNumber ? '✓' : '✗' }}</span>
                <span>At least one number (0-9)</span>
            </li>
            <li :class="hasSpecialChar ? 'text-green-700' : 'text-red-700'" class="flex items-center gap-2">
                <span class="font-bold">{{ hasSpecialChar ? '✓' : '✗' }}</span>
                <span>At least one special character (!@#$%^&*...)</span>
            </li>
        </ul>
        <div v-if="allRequirementsMet" class="mt-3 flex items-center gap-2 rounded-md bg-green-50 px-3 py-2 text-sm font-medium text-green-700">
            <span class="text-lg">✓</span>
            <span>All requirements met!</span>
        </div>
    </div>
</template>

