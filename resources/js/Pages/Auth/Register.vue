<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import PasswordRequirements from '@/Components/PasswordRequirements.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

// Registering needs an invitation (#255). One that was emailed locks the address.
const props = defineProps<{
    invitation: {
        type: 'founder_invitation' | 'member_invitation' | 'join_link';
        token: string;
        email: string | null;
        team: string | null;
    };
}>();

const form = useForm({
    name: '',
    email: props.invitation.email ?? '',
    password: '',
    password_confirmation: '',
    [props.invitation.type]: props.invitation.token,
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => {
            form.reset('password', 'password_confirmation');
        },
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Register" />

        <div class="mb-4 break-words rounded-md bg-brand-50 p-3 text-sm text-gray-700">
            <template v-if="invitation.type === 'founder_invitation'">
                You've been invited to set up your team in TIMS. Create your account, then you'll set up your team.
            </template>
            <template v-else-if="invitation.type === 'member_invitation'">
                You've been invited to join {{ invitation.team }}. Create your account to join.
            </template>
            <template v-else>
                Create your account to ask to join {{ invitation.team }}. A team admin will approve your request.
            </template>
        </div>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="name" value="Name" />

                <TextInput
                    id="name"
                    type="text"
                    class="mt-1 block w-full"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                />

                <InputError class="mt-2" :message="form.errors.name" />
            </div>

            <div class="mt-4">
                <InputLabel for="email" value="Email" />

                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autocomplete="username"
                    :readonly="!!invitation.email"
                    :class="{ 'bg-gray-100 cursor-not-allowed': invitation.email }"
                />

                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4">
                <InputLabel for="password" value="Password" />

                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="new-password"
                />

                <InputError class="mt-2" :message="form.errors.password" />

                <PasswordRequirements :password="form.password" />
            </div>

            <div class="mt-4">
                <InputLabel
                    for="password_confirmation"
                    value="Confirm Password"
                />

                <TextInput
                    id="password_confirmation"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password_confirmation"
                    required
                    autocomplete="new-password"
                />

                <InputError
                    class="mt-2"
                    :message="form.errors.password_confirmation"
                />
            </div>

            <div class="mt-4 flex items-center justify-end">
                <Link
                    :href="route('login')"
                    class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2"
                >
                    Already registered?
                </Link>

                <PrimaryButton
                    class="ms-4"
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing"
                >
                    Register
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
