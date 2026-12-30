<script setup>
// SCRUM-522 (UI-13): the counsellor settings page's Payouts section (#payouts -- the dashboard's "Payouts" link lands
// here): the destination, the available balance and what makes it up, Withdraw, and the payout history. Withdraw asks
// first (useConfirm), showing the amount and where it goes. What may be withdrawn is Support/counsellorPayouts.js.
// SCRUM-532: the pending balance in every currency, and a link to the full earnings and payouts history
// (Pages/Counsellor/Earnings.vue) -- this section keeps only the last 10 payouts.
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import WarningButton from '@/Components/WarningButton.vue';
import ProfileEditButton from '@/Components/ProfileEditButton.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import CommissionFreeNotice from '@/Components/CommissionFreeNotice.vue';
import FeeWaivedBadge from '@/Components/FeeWaivedBadge.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import UpdateCounsellorPayoutDestination from '@/Components/UpdateCounsellorPayoutDestination.vue';
import useConfirm, { inertiaAsPromise } from '@/Composables/useConfirm';
import useFormat from '@/Composables/useFormat';
import useModal from '@/Composables/useModal';
import { DESTINATION_REASONS, otherPendingBalances as otherPendingBalancesOf, payoutAvailability, payoutDestinationLabel, pendingBalanceNote } from '@/Support/counsellorPayouts';
import { t, tChoice } from '@/Support/i18n';

const props = defineProps({
    counsellorId: {
        type: Number,
        required: true,
    },
    // GetCounsellorPayoutOverviewAction -- money in minor units.
    payoutOverview: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(['alert']);

const { modalData, showModal, closeModal } = useModal();
const { dialog, ask, confirm, cancel } = useConfirm();
const { formatDate, formatMoneyOrDash: formatMoney } = useFormat();

const availability = computed(() => payoutAvailability(props.payoutOverview));
const accountTypeLabel = (type) => (type === 'MOBILE_MONEY' ? t('counsellors.profile.payouts.mobile_money') : t('counsellors.profile.payouts.bank_account'));
const destinationLabel = computed(() => payoutDestinationLabel(props.payoutOverview?.payoutAccount, accountTypeLabel));
const amountLabel = computed(() => formatMoney(props.payoutOverview?.availableAmount, props.payoutOverview?.currency));

// Why Withdraw is unavailable, worded (each key literal, so the key checks find them).
const REASONS = {
    on_hold: () => t('counsellors.profile.payouts.on_hold'),
    on_hold_until: ({ until }) => t('counsellors.profile.payouts.on_hold_until', { date: formatDate(until) }),
    no_destination_reason: () => t('counsellors.profile.payouts.no_destination_reason'),
    destination_simulated: () => t('counsellors.profile.payouts.destination_simulated'),
    destination_real_while_simulated: () => t('counsellors.profile.payouts.destination_real_while_simulated'),
    in_progress: () => t('counsellors.profile.payouts.in_progress'),
    below_minimum: ({ minimum }) => t('counsellors.profile.payouts.below_minimum', { amount: formatMoney(minimum, props.payoutOverview?.currency) }),
    nothing_available: () => t('counsellors.profile.payouts.nothing_available'),
};
const disabledReason = computed(() => {
    const { reason, params } = availability.value;

    return reason ? REASONS[reason](params) : '';
});

// A payout's status, worded; anything unknown as the server sends it, lower-cased.
function payoutStatusLabel(status) {
    return {
        PENDING: () => t('counsellors.profile.payouts.status.pending'),
        PROCESSING: () => t('counsellors.profile.payouts.status.processing'),
        SUCCEEDED: () => t('counsellors.profile.payouts.status.succeeded'),
        FAILED: () => t('counsellors.profile.payouts.status.failed'),
    }[status]?.() ?? status.toLowerCase();
}

// SCRUM-532: shown when anything is pending outside the currency the Available Balance shows (one line alone would
// repeat it). SCRUM-544: each line says whether it can be withdrawn only once a destination exists -- before that there
// is no payout currency for a balance to be "not in".
const otherPendingBalances = computed(() => otherPendingBalancesOf(props.payoutOverview));
const balanceNote = (balance) => pendingBalanceNote(balance, availability.value.hasDestination);

const payoutForm = useForm({});

// SCRUM-513/522: confirmed first, with the amount and the destination; a refusal stays in the dialog.
function askToWithdraw() {
    ask({
        title: availability.value.retry ? t('counsellors.profile.payouts.confirm.retry_title') : t('counsellors.profile.payouts.confirm.title'),
        message: t('counsellors.profile.payouts.confirm.message'),
        confirmLabel: t('counsellors.profile.payouts.confirm.confirm', { amount: amountLabel.value }),
        variant: 'primary',
    // SCRUM-569: the kind of balance shown -- the server refuses the payout if payments were switched since.
    }, () => inertiaAsPromise(payoutForm.transform(() => ({ simulated: !!props.payoutOverview?.simulated })), route('payout.trigger'), {
        staleKeys: ['simulated'],
        preserveScroll: true,
        onSuccess: () => emit('alert', { type: 'success', message: t('counsellors.profile.payouts.requested') }),
    }));
}
</script>

<template>
    <PageSection id="payouts" class="scroll-mt-4" :title="t('counsellors.profile.payouts.title')">
        <template #actions>
            <ProfileEditButton
                :aria-label="t('counsellors.settings.payouts.edit_destination')"
                @click="showModal('update payout destination')"
            />
        </template>
        <p class="text-sm text-gray-600">{{ t('counsellors.profile.payouts.intro') }}</p>
        <!-- TT-7.10b/SCRUM-468 -->
        <CommissionFreeNotice class="mt-3" :notice="payoutOverview?.commissionFreeNotice" />

        <div class="mt-4">
            <h3 class="mb-1 text-sm font-semibold text-gray-700">{{ t('counsellors.profile.payouts.destination') }}</h3>
            <p v-if="availability.hasDestination" class="break-words text-sm text-gray-600">
                {{ destinationLabel }}
                <SimulatedBadge v-if="payoutOverview.payoutAccount.isSimulated" class="ml-1" />
            </p>
            <p v-else class="text-sm text-amber-700">{{ t('counsellors.profile.payouts.no_destination') }}</p>
        </div>

        <div class="mt-4">
            <h3 class="mb-1 text-sm font-semibold text-gray-700">{{ t('counsellors.profile.payouts.available') }}</h3>
            <p class="text-lg font-semibold text-gray-900">
                {{ amountLabel }}
                <SimulatedBadge v-if="payoutOverview?.simulated" class="ml-1 align-middle" />
            </p>
            <!-- SCRUM-565: while payments are simulated, the balance is the simulated one (never added to a real one). -->
            <p v-if="payoutOverview?.simulated" class="mt-1 text-xs text-violet-900">{{ t('counsellors.profile.payouts.simulated_balance') }}</p>
            <p v-if="payoutOverview?.heldForRefund?.count" class="mt-1 text-xs text-amber-700">
                {{ tChoice('counsellors.profile.payouts.held_for_refund', payoutOverview.heldForRefund.count, { count: payoutOverview.heldForRefund.count, amount: formatMoney(payoutOverview.heldForRefund.amount, payoutOverview.heldForRefund.currency) }) }}
            </p>

            <ul v-if="payoutOverview?.pendingEarnings?.length" class="mt-2 rounded bg-gray-100 p-3">
                <li
                    v-for="earning in payoutOverview.pendingEarnings"
                    :key="earning.id"
                    class="flex justify-between gap-2 border-b border-gray-200 py-1 text-xs text-gray-600 last:border-b-0"
                >
                    <span class="min-w-0 break-words">
                        {{ t('counsellors.profile.payouts.earning', { gross: formatMoney(earning.grossAmount, earning.currency), fee: formatMoney(earning.feeAmount, earning.currency) }) }}
                        <template v-if="earning.organizationShareAmount > 0">
                            {{ t('counsellors.profile.payouts.organisation_share', { organisation: earning.organizationName || t('counsellors.profile.payouts.organisation_fallback'), amount: formatMoney(earning.organizationShareAmount, earning.currency) }) }}
                        </template>
                        <FeeWaivedBadge
                            v-if="earning.commissionFree"
                            class="ml-1"
                            :label="t('counsellors.profile.payouts.commission_free')"
                            :amount="earning.waivedFeeAmount"
                            :currency="earning.currency"
                        />
                    </span>
                    <span class="shrink-0 whitespace-nowrap font-medium">= {{ formatMoney(earning.netAmount, earning.currency) }}</span>
                </li>
            </ul>
        </div>

        <div v-if="otherPendingBalances.length" class="mt-4">
            <h3 class="mb-1 text-sm font-semibold text-gray-700">{{ t('earnings.pending.title') }}</h3>
            <p class="text-xs text-gray-600">{{ t('earnings.pending.intro') }}</p>
            <ul role="list" class="mt-2">
                <li
                    v-for="balance in payoutOverview.pendingBalances"
                    :key="balance.currency"
                    class="flex flex-wrap justify-between gap-2 border-b border-gray-200 py-1 text-xs text-gray-600 last:border-b-0"
                >
                    <span class="font-medium text-gray-900">{{ formatMoney(balance.amount, balance.currency) }}</span>
                    <span v-if="balanceNote(balance) === 'withdrawable'">{{ t('earnings.pending.withdrawable') }}</span>
                    <span v-else-if="balanceNote(balance) === 'not_withdrawable'">{{ t('earnings.pending.not_withdrawable') }}</span>
                </li>
            </ul>
        </div>

        <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
            <!-- SCRUM-544: with no destination yet, the reason is the way to set one up (the same form as Edit above). -->
            <p v-if="!availability.canWithdraw" id="payout-disabled-reason" class="max-w-md text-xs text-gray-600">
                <button
                    v-if="DESTINATION_REASONS.includes(availability.reason)"
                    type="button"
                    class="inline-flex min-h-[44px] items-center rounded text-left text-sm font-medium text-indigo-700 underline hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                    @click="showModal('update payout destination')"
                >{{ disabledReason }}</button>
                <template v-else>{{ disabledReason }}</template>
            </p>
            <span v-else></span>

            <WarningButton
                v-if="availability.retry"
                :disabled="!availability.canWithdraw"
                :busy="dialog.busy"
                :aria-describedby="availability.canWithdraw ? undefined : 'payout-disabled-reason'"
                @click="askToWithdraw"
            >{{ t('counsellors.profile.payouts.retry') }}</WarningButton>
            <PrimaryButton
                v-else
                :disabled="!availability.canWithdraw"
                :busy="dialog.busy"
                :aria-describedby="availability.canWithdraw ? undefined : 'payout-disabled-reason'"
                @click="askToWithdraw"
            >{{ t('counsellors.profile.payouts.withdraw') }}</PrimaryButton>
        </div>

        <div v-if="payoutOverview?.payoutHistory?.length" class="mt-6">
            <h3 class="mb-1 text-sm font-semibold text-gray-700">{{ t('counsellors.profile.payouts.history') }}</h3>
            <ul>
                <li
                    v-for="payout in payoutOverview.payoutHistory"
                    :key="payout.id"
                    class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 border-b border-gray-200 py-1 text-xs text-gray-600 last:border-b-0"
                >
                    <span>{{ formatDate(payout.createdAt) }}</span>
                    <span>{{ formatMoney(payout.amount, payout.currency) }}</span>
                    <SimulatedBadge v-if="payout.isSimulated" :label="t('earnings.simulated.payout')" />
                    <span
                        class="font-medium"
                        :class="{
                            'text-green-700': payout.status === 'SUCCEEDED',
                            'text-red-700': payout.status === 'FAILED',
                            'text-gray-600': !['SUCCEEDED', 'FAILED'].includes(payout.status),
                        }"
                    >{{ payoutStatusLabel(payout.status) }}</span>
                </li>
            </ul>
        </div>

        <Link
            :href="route('counsellor.earnings', { counsellorId })"
            class="mt-4 inline-flex min-h-[44px] items-center rounded text-sm font-medium text-indigo-700 underline hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
        >{{ t('earnings.section.see_all') }}</Link>
    </PageSection>

    <ConfirmDialog v-bind="dialog" @confirm="confirm" @cancel="cancel">
        <dl class="mt-4 space-y-2 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm">
            <div class="flex justify-between gap-4">
                <dt class="text-gray-600">{{ t('counsellors.profile.payouts.confirm.amount') }}</dt>
                <dd class="font-semibold text-gray-900">{{ amountLabel }}</dd>
            </div>
            <div class="flex justify-between gap-4">
                <dt class="text-gray-600">{{ t('counsellors.profile.payouts.confirm.destination') }}</dt>
                <dd class="break-words text-right text-gray-900">{{ destinationLabel }}</dd>
            </div>
        </dl>
    </ConfirmDialog>

    <UpdateCounsellorPayoutDestination
        :payout-account="payoutOverview?.payoutAccount"
        :show="modalData.show && modalData.type == 'update payout destination'"
        @close-modal="closeModal"
    />
</template>
