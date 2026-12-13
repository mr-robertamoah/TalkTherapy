<script setup>
import { computed } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const props = defineProps({
    status: {
        type: String,
    },
});

const form = useForm({});

const submit = () => {
    form.post(route('verification.send'));
};

const verificationLinkSent = computed(() => props.status === 'verification-link-sent');
</script>

<template>
    <GuestLayout>
        <Head :title="t('auth_pages.verify_email.title')" />

        <!-- SCRUM-528: every auth page names itself in a level-one heading. -->
        <h1 class="mb-4 text-lg font-medium text-gray-900">{{ t('auth_pages.verify_email.title') }}</h1>

        <div class="mb-4 text-sm text-gray-600">
            {{ t('auth_pages.verify_email.intro') }}
        </div>

        <div class="mb-4 font-medium text-sm text-green-600" v-if="verificationLinkSent">
            {{ t('auth_pages.verify_email.link_sent') }}
        </div>

        <form @submit.prevent="submit">
            <div class="mt-4 flex items-center justify-between">
                <PrimaryButton :busy="form.processing">
                    {{ t('auth_pages.verify_email.resend') }}
                </PrimaryButton>

                <Link
                    :href="route('logout')"
                    method="post"
                    as="button"
                    class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                    >{{ t('auth_pages.verify_email.log_out') }}</Link
                >
            </div>
        </form>
    </GuestLayout>
</template>
