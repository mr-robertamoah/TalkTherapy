<script setup>
// SCRUM-545 (P8-5): the organisation dashboard's "Payouts" section, beside the payout account. Every owner and admin
// sees the available balance (in the payout account's currency; others are listed as not payable), why payouts are on
// hold, the minimum and the recent payouts (date, amount, status). Only an owner gets Withdraw, confirmed first. The
// server decides all of it (OrganizationPayoutService::getDashboardSection()) and checks it all again on Withdraw.
// SCRUM-546: links to the full revenue page.
// SCRUM-567 (SCRUM-561 M5): while payments are simulated the balance is the simulated one (`simulated`), labelled, and
// simulated payouts read "Simulated: not sent". A payout account of the other kind can't be paid (`accountMessage`).
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import useConfirm, { inertiaAsPromise } from '@/Composables/useConfirm';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';

const props = defineProps({
    organizationId: {
        type: [Number, String],
        required: true,
    },
    // { currency, available, otherBalances, minimum, hold, holdMessage, canStart, simulated, accountMessage, isOwner,
    // canWithdraw, payouts: [{ id, amount, currency, isSimulated, status, createdAt }] }
    section: {
        type: Object,
        required: true,
    },
})

const emit = defineEmits(['alert'])

const { formatDate, formatMoneyOrDash: formatMoney } = useFormat()
const { dialog, ask, confirm, cancel } = useConfirm()

const availableLabel = computed(() => formatMoney(props.section.available, props.section.currency))
const minimumLabel = computed(() => formatMoney(props.section.minimum, props.section.currency))
const hasAccount = computed(() => !!props.section.currency)

// Why Withdraw can't be used, when there's no hold to explain it.
const blockedNote = computed(() => {
    if (props.section.canWithdraw || props.section.holdMessage || props.section.accountMessage) return ''
    if (!(props.section.available > 0)) return t('organizations.payouts.nothing_yet')
    if (props.section.minimum != null && props.section.available < props.section.minimum) {
        return t('organizations.payouts.below_minimum', { amount: minimumLabel.value })
    }

    return ''
})

// Literal keys (tests/js/i18n.test.mjs).
const STATUS = {
    PENDING: { label: () => t('organizations.payouts.status.pending'), classes: 'bg-gray-100 text-gray-800' },
    PROCESSING: { label: () => t('organizations.payouts.status.processing'), classes: 'bg-amber-100 text-amber-800' },
    SUCCEEDED: { label: () => t('organizations.payouts.status.succeeded'), classes: 'bg-green-100 text-green-800' },
    FAILED: { label: () => t('organizations.payouts.status.failed'), classes: 'bg-red-100 text-red-800' },
}
const statusOf = (payout) => STATUS[payout.status] ?? STATUS.PENDING

const form = useForm({})

function askToWithdraw() {
    ask({
        title: t('organizations.payouts.confirm.title'),
        message: props.section.simulated ? t('organizations.payouts.simulated.confirm') : t('organizations.payouts.confirm.message'),
        confirmLabel: t('organizations.payouts.confirm.confirm', { amount: availableLabel.value }),
        variant: 'primary',
    // SCRUM-569: the kind of balance shown -- refused (409) if payments were switched since; a page from before the
    // field existed gets "please reload".
    }, () => inertiaAsPromise(form.transform(() => ({ simulated: !!props.section.simulated })), route('organizations.payouts.store', { organizationId: props.organizationId }), {
        staleKeys: ['simulated'],
        preserveScroll: true,
        onSuccess: () => emit('alert', { type: 'success', message: t('organizations.payouts.requested') }),
    }))
}
</script>

<template>
    <PageSection id="payouts" class="scroll-mt-4" :title="t('organizations.payouts.title')">
        <p class="text-sm text-gray-600">{{ t('organizations.payouts.intro') }}</p>

        <p v-if="section.holdMessage" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ section.holdMessage }}
        </p>
        <p v-else-if="section.accountMessage" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ section.accountMessage }}
        </p>

        <div v-if="hasAccount" class="mt-4">
            <h3 class="text-sm font-semibold text-gray-700">{{ t('organizations.payouts.available') }}</h3>
            <p class="mt-1 text-2xl font-semibold text-gray-900">
                {{ availableLabel }}
                <SimulatedBadge v-if="section.simulated" class="ml-1 align-middle" />
            </p>
            <p v-if="section.simulated" class="mt-1 text-xs text-violet-900">{{ t('organizations.payouts.simulated.balance') }}</p>
            <p v-if="section.minimum != null" class="mt-1 text-xs text-gray-600">{{ t('organizations.payouts.minimum', { amount: minimumLabel }) }}</p>
        </div>

        <div v-if="section.otherBalances.length" class="mt-4 text-sm text-gray-700">
            <p v-if="hasAccount">{{ t('organizations.payouts.other_balances') }}</p>
            <p v-else>{{ t('organizations.payouts.pending_no_account') }}</p>
            <ul class="mt-1 space-y-1">
                <li v-for="balance in section.otherBalances" :key="balance.currency" class="flex flex-wrap gap-x-2">
                    <span class="font-medium text-gray-900">{{ formatMoney(balance.amount, balance.currency) }}</span>
                    <span v-if="hasAccount" class="text-gray-600">{{ t('organizations.payouts.not_payable') }}</span>
                    <SimulatedBadge v-if="section.simulated" />
                </li>
            </ul>
        </div>

        <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <p v-if="blockedNote" id="organization-payout-blocked" class="text-xs text-gray-600">{{ blockedNote }}</p>
            <p v-else-if="!section.isOwner" class="text-xs text-gray-600">{{ t('organizations.payouts.owner_only') }}</p>
            <PrimaryButton
                v-if="section.isOwner"
                class="w-full justify-center sm:ml-auto sm:w-auto"
                :disabled="!section.canWithdraw"
                :aria-describedby="blockedNote ? 'organization-payout-blocked' : undefined"
                @click="askToWithdraw"
            >{{ t('organizations.payouts.withdraw') }}</PrimaryButton>
        </div>

        <h3 class="mt-6 text-sm font-semibold text-gray-700">{{ t('organizations.payouts.recent') }}</h3>
        <p v-if="!section.payouts.length" class="mt-1 text-sm text-gray-600">{{ t('organizations.payouts.none') }}</p>
        <ul v-else class="mt-2 divide-y divide-gray-100 rounded-md border border-gray-200">
            <li v-for="payout in section.payouts" :key="payout.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                <span class="text-gray-600">{{ formatDate(payout.createdAt) }}</span>
                <span class="font-medium text-gray-900">{{ formatMoney(payout.amount, payout.currency) }}</span>
                <SimulatedBadge v-if="payout.isSimulated" :label="t('organizations.payouts.simulated.payout')" />
                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusOf(payout).classes">{{ statusOf(payout).label() }}</span>
            </li>
        </ul>

        <!-- SCRUM-546: the full revenue page (earnings by month and counsellor, every payout), for every owner and admin. -->
        <Link
            :href="route('organizations.revenue', { organizationId })"
            class="mt-4 inline-flex min-h-[44px] items-center rounded text-sm font-semibold text-blue-600 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500"
        >{{ t('organizations.payouts.see_all') }}</Link>
    </PageSection>

    <ConfirmDialog v-bind="dialog" @confirm="confirm" @cancel="cancel" />
</template>
