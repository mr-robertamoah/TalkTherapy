<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import PasswordHints from '@/Components/PasswordHints.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const props = defineProps({
    email: {
        type: String,
        required: true,
    },
    token: {
        type: String,
        required: true,
    },
    // SCRUM-455: signed in as another account than the link's -- nothing to do here until signed out.
    otherAccount: {
        type: String,
        default: null,
    },
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.reset_password.title')" />

        <!-- SCRUM-528: every auth page names itself in a level-one heading. -->
        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.reset_password.title') }}</h1>

        <p v-if="otherAccount" role="alert" class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
            {{ otherAccount }}
        </p>

        <form v-else @submit.prevent="submit">
            <div>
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

            <div class="flex items-center justify-end mt-4">
                <PrimaryButton :busy="form.processing">
                    {{ t('auth_pages.reset_password.submit') }}
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
