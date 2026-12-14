<script setup>
// SCRUM-533: the reconciliation page's "Refunds and reversals" cell, for a pay-per-use charge or a retainer invoice --
// each refund (status, amount, date) and what ReconcileOrgFinancedRefundAction did about it (`refundOutcome`: the
// counsellors' shares reversed, or a share that couldn't be reversed automatically). The CSV and PDF word the same (OrganizationReconciliationFormat::refunds).
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

defineProps({
    refunds: { type: Array, default: () => [] },
    // { reversedAmount, needsManualReview } or null.
    outcome: { type: Object, default: null },
    currency: { type: String, default: '' },
})

const { formatDate, formatMoney } = useFormat()

// Literal keys (greppable -- tests/js/i18n.test.mjs).
const REFUND_TEXT = {
    PENDING: () => t('payments.refund.PENDING'),
    PROCESSING: () => t('payments.refund.PROCESSING'),
    SUCCESS: () => t('payments.refund.SUCCESS'),
    FAILED: () => t('payments.refund.FAILED'),
    unknown: () => t('payments.refund.unknown'),
}

const refundText = (status) => (REFUND_TEXT[status] ?? REFUND_TEXT.unknown)()
</script>

<template>
    <ul v-if="refunds.length || outcome" class="space-y-1">
        <li v-for="refund in refunds" :key="refund.id">
            {{ refund.amount != null
                ? t('payments.refund.with_amount', { status: refundText(refund.status), amount: formatMoney(refund.amount, refund.currency || currency) })
                : refundText(refund.status) }}
            <span v-if="refund.createdAt" class="text-xs text-gray-500">(<time :datetime="refund.createdAt">{{ formatDate(refund.createdAt) }}</time>)</span>
        </li>
        <li v-if="outcome?.reversedAmount != null" class="text-gray-700">
            {{ t('organizations.reconciliation.refund_outcome.reversed', { amount: formatMoney(outcome.reversedAmount, currency) }) }}
        </li>
        <li v-if="outcome?.needsManualReview" class="font-medium text-red-700">
            {{ t('organizations.reconciliation.refund_outcome.needs_review') }}
        </li>
    </ul>
    <span v-else class="text-gray-500">--</span>
</template>
