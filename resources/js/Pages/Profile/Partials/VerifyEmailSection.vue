<script setup>
// SCRUM-41: near the top of the profile now, in plain words, with a real button.
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { t } from '@/Support/i18n';

defineProps({
    status: {
        type: String,
    },
    email: {
        type: String,
    },
});

const sending = ref(false);

function send() {
    if (sending.value) return;
    sending.value = true;
    router.post(route('verification.send'), {}, {
        preserveScroll: true,
        onFinish: () => { sending.value = false; },
    });
}
</script>

<template>
    <section>
        <h2 class="text-lg font-medium text-gray-900">{{ t('profile.verify_email.title') }}</h2>

        <p v-if="!email" class="mt-1 text-sm text-gray-700">
            {{ t('profile.verify_email.no_email') }}
        </p>

        <template v-else>
            <p class="mt-1 text-sm text-gray-700">
                <span class="font-medium break-all">{{ email }}</span> {{ t('profile.verify_email.unverified') }}
            </p>
            <p class="mt-2 text-sm text-gray-700">
                {{ t('profile.verify_email.how') }}
            </p>

            <p role="status" class="mt-2 text-sm font-medium" :class="status === 'verification-link-sent' ? 'text-green-700' : 'text-amber-800'">
                {{ status === 'verification-link-sent' ? t('profile.verify_email.link_sent') : status === 'verification-throttled' ? t('profile.verify_email.throttled') : '' }}
            </p>

            <PrimaryButton class="mt-4" :disabled="sending" @click="send">
                {{ sending ? t('profile.verify_email.sending') : t('profile.verify_email.send') }}
            </PrimaryButton>
        </template>
    </section>
</template>
