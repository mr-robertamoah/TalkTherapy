<script setup>
import GoogleSignInButton from '@/Components/GoogleSignInButton.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import OrDivider from '@/Components/OrDivider.vue';
import PasswordHints from '@/Components/PasswordHints.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TermsAgreementCheckbox from '@/Components/TermsAgreementCheckbox.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

defineProps({
    // SCRUM-454: "Continue with Google" -- only when it's switched on and configured.
    googleSignIn: {
        type: Boolean,
        default: false,
    },
});

const form = useForm({
    username: '',
    password: '',
    password_confirmation: '',
    // SCRUM-586: required -- the server refuses an account without it.
    terms: false,
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.register.title')" />

        <!-- SCRUM-528: every auth page names itself in a level-one heading. -->
        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.register.title') }}</h1>

        <template v-if="googleSignIn">
            <GoogleSignInButton :href="route('auth.google.redirect')" />
            <OrDivider />
        </template>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="username" :value="t('auth_pages.fields.username')" />

                <TextInput
                    id="username"
                    type="text"
                    class="mt-1 block w-full"
                    v-model="form.username"
                    required
                    autofocus
                    autocomplete="username"
                />

                <InputError class="mt-2" :message="form.errors.username" />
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

            <TermsAgreementCheckbox v-model="form.terms" class="mt-4" :error="form.errors.terms" />

            <div class="flex items-center justify-end mt-4">
                <Link
                    :href="route('login')"
                    class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                >
                    {{ t('auth_pages.register.login_link') }}
                </Link>

                <PrimaryButton class="ms-4 text-nowrap" :busy="form.processing">
                    {{ t('auth_pages.register.submit') }}
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
