<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import GoogleSignInButton from '@/Components/GoogleSignInButton.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import OrDivider from '@/Components/OrDivider.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { t } from '@/Support/i18n';

defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
    // SCRUM-453: "Continue with Google" -- only when it's switched on and configured.
    googleSignIn: {
        type: Boolean,
        default: false,
    },
});

// SCRUM-453: why a Google sign-in didn't go ahead -- always our own neutral words, never Google's.
const page = usePage()
const googleError = computed(() => page.props.errors?.google)

const form = useForm({
    username: '',
    email: '',
    password: '',
    remember: false,
});

const useUsername = ref(true)

// SCRUM-423: sent here because this browser's session ended (Support/sessionEnded.js). Says nothing of why.
const sessionEnded = new URLSearchParams(window.location.search).get('session') === 'ended'

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.login.title')" />

        <!-- SCRUM-528: every auth page names itself in a level-one heading. -->
        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.login.title') }}</h1>

        <div v-if="status" class="mb-4 font-medium text-sm text-green-600">
            {{ status }}
        </div>
        <div v-else-if="sessionEnded" role="status" class="mb-4 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
            {{ t('auth_pages.login.session_ended') }}
        </div>

        <div v-if="googleError" role="alert" class="mb-4 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
            {{ googleError }}
        </div>

        <template v-if="googleSignIn">
            <GoogleSignInButton :href="route('auth.google.redirect')" />
            <OrDivider />
        </template>

        <form @submit.prevent="submit">
            <div v-if="useUsername">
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

            <div v-if="!useUsername">
                <InputLabel for="email" :value="t('auth_pages.fields.email')" />

                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                />

                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4">
                <InputLabel for="password" :value="t('auth_pages.fields.password')" />

                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                />

                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="block mt-4">
                <label class="flex items-center">
                    <Checkbox name="use username" v-model:checked="useUsername" />
                    <span class="ms-2 text-sm text-gray-600">{{ t('auth_pages.login.use_username') }}</span>
                </label>
            </div>

            <div class="block mt-4">
                <label class="flex items-center">
                    <Checkbox name="remember" v-model:checked="form.remember" />
                    <span class="ms-2 text-sm text-gray-600">{{ t('auth_pages.login.remember') }}</span>
                </label>
            </div>

            <!-- SCRUM-528: wraps on phones -- the links share a line, the button gets its own full-width one. -->
            <div class="mt-4 flex flex-wrap items-center justify-end gap-x-4 gap-y-3">
                <Link
                    :href="route('register')"
                    class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                >
                    {{ t('auth_pages.login.register_link') }}
                </Link>

                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                >
                    {{ t('auth_pages.login.forgot_link') }}
                </Link>

                <PrimaryButton class="w-full sm:w-auto text-nowrap" :busy="form.processing">
                    {{ t('auth_pages.login.submit') }}
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
