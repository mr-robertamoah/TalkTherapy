<script setup>
// SCRUM-522 (UI-13): the counsellor settings page's Verification section (#verification): the stages to certification,
// the verification status (SCRUM-30/31) with its "verify" action, and what to do next. A reminder email's link
// (?verify=1) opens the verify form, when they may ask now.
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import CounsellorCreationSteps from '@/Components/CounsellorCreationSteps.vue';
import CounsellorVerificationStatusCard from '@/Components/CounsellorVerificationStatusCard.vue';
import CounsellorVerifyModal from './CounsellorVerifyModal.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    counsellor: {
        type: Object,
        required: true,
    },
    counsellorCreationStep: {
        type: Number,
        default: 1,
    },
});

const emit = defineEmits(['alert']);

const verifying = ref(false);

onMounted(() => {
    const verification = props.counsellor.verification;
    if (new URLSearchParams(window.location.search).has('verify') && verification?.mayRequest && !verification?.hasPendingRequest)
        verifying.value = true;
});

const linkClass = 'mx-1 rounded bg-gray-200 p-1 font-bold';
</script>

<template>
    <PageSection id="verification" class="scroll-mt-4" :title="t('counsellors.settings.verification.title')">
        <p class="text-sm text-gray-600">{{ t('counsellors.profile.account_status.intro_own') }}</p>

        <div class="mb-2 mt-4">
            <CounsellorCreationSteps :current-step="counsellorCreationStep" />
        </div>

        <div class="mt-4 space-y-4">
            <CounsellorVerificationStatusCard
                v-if="counsellor.verification"
                class="w-full"
                :verification="counsellor.verification"
                @verify="verifying = true"
            />
            <p v-if="counsellorCreationStep == 2" class="text-sm text-gray-600">
                {{ t('counsellors.profile.account_status.verified_start') }}
                <Link :href="route('home')" :class="linkClass">{{ t('counsellors.profile.account_status.verified_link') }}</Link>
                {{ t('counsellors.profile.account_status.verified_end') }}
            </p>
            <p v-if="counsellorCreationStep >= 3" class="text-sm text-gray-600">
                {{ t('counsellors.profile.account_status.certified_start') }}
                <Link :href="route('therapies')" :class="linkClass">{{ t('counsellors.profile.account_status.certified_link') }}</Link>
                {{ t('counsellors.profile.account_status.certified_end') }}
            </p>
        </div>
    </PageSection>

    <CounsellorVerifyModal
        :show="verifying"
        :counsellor="counsellor"
        @close="verifying = false"
        @alert="(data) => emit('alert', data)"
    />
</template>
