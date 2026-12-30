<script setup>
// SCRUM-574 (SCRUM-573): the link in an account invite -- the person an administrator created an account for chooses
// its password (AcceptInviteController), which also confirms their email. `problem`: the link has expired or isn't
// valid (ask the administrator for a new one), or the account already has a password.
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import PasswordHints from '@/Components/PasswordHints.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const props = defineProps({
    email: { type: String, default: '' },
    token: { type: String, required: true },
    problem: { type: String, default: null },
});

const form = useForm({
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('invite.store', { token: props.token }), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.accept_invite.title')" />

        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.accept_invite.title') }}</h1>

        <div v-if="problem" class="space-y-4">
            <p role="alert" class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">{{ problem }}</p>
            <Link :href="route('login')" class="inline-block text-sm text-gray-700 underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                {{ t('auth_pages.accept_invite.sign_in') }}
            </Link>
        </div>

        <form v-else @submit.prevent="submit">
            <p class="mb-4 text-sm text-gray-600">{{ t('auth_pages.accept_invite.intro') }}</p>

            <div>
                <InputLabel for="email" :value="t('auth_pages.fields.email')" />
                <TextInput id="email" type="email" class="mt-1 block w-full bg-gray-50" v-model="form.email" readonly autocomplete="username" />
                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4">
                <InputLabel for="password" :value="t('auth_pages.fields.password')" />
                <TextInput
                    id="password"
                    aria-describedby="password-hints"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autofocus
                    autocomplete="new-password"
                />
                <InputError class="mt-2" :message="form.errors.password" />
                <PasswordHints />
            </div>

            <div class="mt-4">
                <InputLabel for="password_confirmation" :value="t('auth_pages.fields.confirm_password')" />
                <TextInput
                    id="password_confirmation"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password_confirmation"
                    required
                    autocomplete="new-password"
                />
                <InputError class="mt-2" :message="form.errors.password_confirmation" />
            </div>

            <div class="flex items-center justify-end mt-4">
                <PrimaryButton :busy="form.processing">{{ t('auth_pages.accept_invite.submit') }}</PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
