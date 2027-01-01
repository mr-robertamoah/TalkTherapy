<script setup>
import { computed } from 'vue';
import { compensationTermsSummary } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';
import useFormat from '@/Composables/useFormat';

// SCRUM-607: fixed terms are minor units (pesewas, cents), like every other amount.
const { formatMoneyOrDash } = useFormat();

// SCRUM-541 (P8-1): a compensation negotiation's proposed terms (a request's `proposedTerms`) and, when they carry one,
// the organisation's share of the counsellor's personal earnings -- the one summary shown wherever such a request can
// be answered: the counsellor's queue (MyOrganizationRequestQueueSection), the organisation's (RequestQueueSection) and
// the generic request badge (RequestBadge).
const props = defineProps({
    terms: {
        type: Object,
        default: null,
    },
})

const summary = computed(() => compensationTermsSummary(props.terms))

const termsText = computed(() => {
    const { code, amount, currency, percentage } = summary.value

    return {
        free: () => t('organizations.counsellors.compensation.free'),
        fixed: () => formatMoneyOrDash(amount, currency),
        percentage_of_counsellor_rate: () => t('organizations.counsellors.compensation.percentage_of_counsellor_rate', { percentage }),
        percentage_of_negotiated_rate: () => t('organizations.counsellors.compensation.percentage_of_negotiated_rate', { percentage }),
    }[code]?.() ?? t('organizations.terms.summary.unknown')
})
</script>

<template>
    <div class="min-w-0 text-xs break-words">
        <div class="text-gray-700">{{ t('organizations.terms.summary.proposed', { terms: termsText }) }}</div>
        <div v-if="summary.share" class="font-medium text-gray-900">{{ t('organizations.revenue_share.summary', { percentage: summary.share }) }}</div>
        <!-- SCRUM-547 (P8-7): the organisation is named to clients while the share applies (never the share). -->
        <div v-if="summary.share" class="text-gray-600">{{ t('organizations.revenue_share.public_notice') }}</div>
    </div>
</template>
