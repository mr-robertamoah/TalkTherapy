<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const form = useForm({
    password: '',
});

const submit = () => {
    form.post(route('password.confirm'), {
        onFinish: () => form.reset(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.confirm_password.title')" />

        <!-- SCRUM-528: every auth page names itself in a level-one heading. -->
        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.confirm_password.title') }}</h1>

        <div class="mb-4 text-sm text-gray-600">
            {{ t('auth_pages.confirm_password.intro') }}
        </div>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="password" :value="t('auth_pages.fields.password')" />
                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                    autofocus
                />
                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="flex justify-end mt-4">
                <PrimaryButton class="ms-4" :busy="form.processing">
                    {{ t('auth_pages.confirm_password.submit') }}
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
