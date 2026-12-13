<script setup>
// SCRUM-30/31: a counsellor's own view of their verification, on their profile -- where it stands,
// until when, and the way to (re-)verify (the profile's existing verify form, via `verify`).
// Everything comes from the server (CounsellorVerification::projection for the owner).
import { computed } from 'vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'
import PrimaryButton from './PrimaryButton.vue'
import CounsellorVerificationBadge from './CounsellorVerificationBadge.vue'

const props = defineProps({
    verification: { type: Object, required: true },
})

defineEmits(['verify'])

const { formatDate: formatDay } = useFormat()

function formatDate(value) {
    return value ? formatDay(value, { day: 'numeric', month: 'long', year: 'numeric' }) : ''
}

const message = computed(() => {
    const v = props.verification

    if (v.hasPendingRequest) {
        return v.state === 'verified'
            ? t('counsellors.verification.own.re_verification_pending', { date: formatDate(v.expiresAt) })
            : t('counsellors.verification.own.request_pending')
    }

    switch (v.state) {
        case 'verified':
            return v.renewalOpen
                ? t('counsellors.verification.own.renewal_open', { date: formatDate(v.expiresAt) })
                : t('counsellors.verification.own.verified_until', { date: formatDate(v.expiresAt) })
        case 'lapsed':
            return t('counsellors.verification.own.lapsed', { date: formatDate(v.expiresAt) })
        case 'revoked':
            return t('counsellors.verification.own.revoked')
        default:
            return t('counsellors.verification.own.unverified')
    }
})

const buttonLabel = computed(() => props.verification.state === 'unverified' ? t('counsellors.verification.own.request') : t('counsellors.verification.own.re_verify'))
const canRequest = computed(() => props.verification.mayRequest && !props.verification.hasPendingRequest)
</script>

<template>
    <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
        <div class="flex flex-wrap items-center gap-2">
            <div class="text-sm font-semibold text-gray-900">{{ t('counsellors.verification.own.title') }}</div>
            <CounsellorVerificationBadge :verification="verification" />
        </div>
        <p class="mt-2 text-sm text-gray-600">{{ message }}</p>
        <div v-if="canRequest" class="mt-3 flex justify-end">
            <PrimaryButton @click="$emit('verify')">{{ buttonLabel }}</PrimaryButton>
        </div>
    </div>
</template>
