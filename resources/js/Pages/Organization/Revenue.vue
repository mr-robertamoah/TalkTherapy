<script setup>
// SCRUM-546 (P8-6): a provider organisation's revenue page (OrganizationRevenueController@index), for its owners and
// admins, linked from the dashboard's Payouts section. Where the money is (every currency), why payouts are held, then
// one list at a time: earnings as monthly totals per counsellor (never a payment, client or session), or payouts (each
// failure in plain words). Filters: months (earnings) or days (payouts), status, counsellor (earnings). 20 a page,
// numbered pages in the URL.
// Read-only: owners withdraw on the dashboard.
// SCRUM-567 (SCRUM-561 M5): what simulated payments would have earned is its own labelled section after the real
// balances (only when there is some), never added in; simulated rows in the lists carry a label among the real ones.
import { computed, ref, useId, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PageSection from '@/Components/PageSection.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import TextInput from '@/Components/TextInput.vue'
import useFormat from '@/Composables/useFormat'
import { datesForKind, failureCode, hasRevenueFilters, KIND_EARNINGS, KIND_PAYOUTS, knownStatus, monthStart, revenueQuery, statusTone } from '@/Support/organizationRevenue'
import { revenueSharePercent } from '@/Support/organizationStatus'
import { t } from '@/Support/i18n'

const props = defineProps({
    // { id, name }
    organization: { type: Object, required: true },
    // 'earnings' or 'payouts'.
    kind: { type: String, default: KIND_EARNINGS },
    // A paginated resource: { data, meta, links }. Earnings: { month, counsellor: { id, name }, currency, status,
    // shareBps, isSimulated, shares, baseTotal, amountTotal }. Payouts: { id, reference, amount, currency, isSimulated,
    // status, failure, createdAt, updatedAt }. Minor units.
    rows: { type: Object, required: true },
    // The filters in force ({ from, to, status, counsellor }, only those given).
    filters: { type: Object, default: () => ({}) },
    // The statuses this list's rows can have.
    statuses: { type: Array, default: () => [] },
    // The counsellors this organisation has taken a share from: [{ id, name }].
    counsellors: { type: Array, default: () => [] },
    // { payoutCurrency, balances: [{ currency, available, waiting, inPayout, paidOut, reversed }], simulatedBalances (the
    // same, simulated), simulatedPayable (payments are simulated now: only a simulated balance can be withdrawn),
    // accountKindMismatch (the payout account is the other kind, so nothing can be paid to it), hold, holdMessage }
    summary: { type: Object, required: true },
})

// Literal keys (tests/js/i18n.test.mjs).
const EARNING_STATUS = {
    PENDING: () => t('organizations.revenue.earning_status.PENDING'),
    PROCESSING: () => t('organizations.revenue.earning_status.PROCESSING'),
    PAID_OUT: () => t('organizations.revenue.earning_status.PAID_OUT'),
    REVERSED: () => t('organizations.revenue.earning_status.REVERSED'),
    unknown: () => t('organizations.revenue.earning_status.unknown'),
}
const PAYOUT_STATUS = {
    PENDING: () => t('organizations.revenue.payout_status.PENDING'),
    PROCESSING: () => t('organizations.revenue.payout_status.PROCESSING'),
    SUCCEEDED: () => t('organizations.revenue.payout_status.SUCCEEDED'),
    FAILED: () => t('organizations.revenue.payout_status.FAILED'),
    unknown: () => t('organizations.revenue.payout_status.unknown'),
}
const FAILURE = {
    transfer_failed: () => t('organizations.revenue.failure.transfer_failed'),
    refunded: () => t('organizations.revenue.failure.refunded'),
    account_changed: () => t('organizations.revenue.failure.account_changed'),
    switched_off: () => t('organizations.revenue.failure.switched_off'),
    not_eligible: () => t('organizations.revenue.failure.not_eligible'),
    billing_suspended: () => t('organizations.revenue.failure.billing_suspended'),
    no_account: () => t('organizations.revenue.failure.no_account'),
    account_not_approved: () => t('organizations.revenue.failure.account_not_approved'),
    account_waiting: () => t('organizations.revenue.failure.account_waiting'),
}
const BALANCES = [
    { key: 'available', label: (balance, simulated) => availableLabel(balance, simulated) },
    { key: 'waiting', label: () => t('organizations.revenue.summary.waiting') },
    { key: 'inPayout', label: () => t('organizations.revenue.summary.in_payout') },
    { key: 'paidOut', label: () => t('organizations.revenue.summary.paid_out') },
    { key: 'reversed', label: () => t('organizations.revenue.summary.reversed') },
]

const { formatDate, formatMoney } = useFormat()
const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const ids = { from: useId(), to: useId(), status: useId(), counsellor: useId(), list: useId() }
const form = ref(blankForm(props.filters))
const loading = ref(false)

watch(() => props.filters, (filters) => { form.value = blankForm(filters) })

function blankForm(filters) {
    return { from: filters?.from ?? '', to: filters?.to ?? '', status: filters?.status ?? '', counsellor: filters?.counsellor != null ? String(filters.counsellor) : '' }
}

const isPayouts = computed(() => props.kind === KIND_PAYOUTS)
const pageUrl = computed(() => route('organizations.revenue', { organizationId: props.organization.id }))
const filtered = computed(() => hasRevenueFilters(props.filters, props.kind))
// A tab keeps the dates, converted to what that list takes (months for earnings, days for payouts -- datesForKind());
// the other list's status and the counsellor (earnings only) are dropped by revenueQuery().
const tabUrl = (kind) => route('organizations.revenue', { organizationId: props.organization.id, ...revenueQuery(datesForKind(props.filters, kind), kind) })
// Review fix: a page past the end (rows exist, none on this page) says so, with a way back to page 1.
const pastEnd = computed(() => !props.rows.data?.length && (props.rows.meta?.total ?? 0) > 0)
const firstPageUrl = computed(() => route('organizations.revenue', { organizationId: props.organization.id, ...revenueQuery(props.filters, props.kind) }))

// Review fix: "available" only where it is -- a currency the payout account can't receive is pending, not payable; while
// payouts are on hold it is available once they resume. SCRUM-567: a simulated balance is only ever "available" while
// payments are simulated (no payout claims it once the switch is off), and then only as what would be; while they are,
// the real balance waits for real payments (Withdraw pays only the simulated one). A payout account of the other kind
// can't be paid (the dashboard's accountMessage).
function availableLabel(balance, simulated = false) {
    if (simulated && !props.summary.simulatedPayable) return t('organizations.revenue.simulated.not_payable')
    if (!simulated && props.summary.simulatedPayable) return t('organizations.revenue.simulated.real_while_simulated')
    if (simulated && props.summary.accountKindMismatch) return t('organizations.revenue.simulated.account_real')
    if (!simulated && props.summary.accountKindMismatch) return t('organizations.revenue.summary.account_simulated')
    if (props.summary.payoutCurrency && props.summary.payoutCurrency !== balance.currency) return t('organizations.revenue.summary.pending_not_payable')
    if (props.summary.hold) return t('organizations.revenue.summary.available_held')

    return simulated ? t('organizations.revenue.simulated.available') : t('organizations.revenue.summary.available')
}

const simulatedBalances = computed(() => props.summary.simulatedBalances ?? [])

const emptyText = computed(() => {
    if (isPayouts.value) return filtered.value ? t('organizations.revenue.payouts.empty_filtered') : t('organizations.revenue.payouts.empty')

    return filtered.value ? t('organizations.revenue.earnings.empty_filtered') : t('organizations.revenue.earnings.empty')
})

function visit(url, data = {}) {
    router.get(url, data, {
        preserveState: true,
        preserveScroll: true,
        onStart: () => { loading.value = true },
        onFinish: () => { loading.value = false },
    })
}

function apply() {
    visit(pageUrl.value, revenueQuery(form.value, props.kind))
}

function clear() {
    form.value = blankForm({})
    visit(pageUrl.value, revenueQuery({}, props.kind))
}

// Days and months in UTC -- as the filter counts days and the server groups months.
function day(value) {
    return value ? formatDate(value, { year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC' }) : '--'
}

function month(value) {
    const start = monthStart(value)

    return start ? formatDate(start, { year: 'numeric', month: 'long', timeZone: 'UTC' }) : '--'
}

function statusLabel(status, kind = props.kind) {
    return (kind === KIND_PAYOUTS ? PAYOUT_STATUS : EARNING_STATUS)[knownStatus(status, kind)]()
}

const share = (bps) => `${revenueSharePercent(bps) ?? '0'}%`
</script>

<template>
    <Head :title="t('organizations.revenue.title')" />

    <AuthenticatedLayout>
        <div class="my-8 w-full sm:w-[90%] md:w-[75%] mx-auto px-4 sm:px-0 space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="min-w-0">
                    <h1 class="text-2xl font-bold text-gray-900 break-words">{{ t('organizations.revenue.heading', { name: organization.name }) }}</h1>
                    <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                </div>
                <Link
                    :href="`${route('organizations.dashboard', { organizationId: organization.id })}#payouts`"
                    class="inline-flex min-h-[44px] items-center text-sm text-blue-600 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
                >{{ t('organizations.back_to_dashboard') }}</Link>
            </div>

            <Card class="text-sm text-gray-700">
                <p>{{ t('organizations.revenue.intro') }}</p>
                <p class="mt-2 text-gray-600">{{ t('organizations.revenue.withdraw_note') }}</p>
            </Card>

            <PageSection :title="t('organizations.revenue.summary.title')">
                <p class="text-sm text-gray-600">{{ t('organizations.revenue.summary.intro') }}</p>

                <p v-if="summary.holdMessage" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
                    {{ summary.holdMessage }}
                </p>

                <p v-if="!summary.balances?.length" class="mt-3 text-sm text-gray-700">{{ t('organizations.revenue.summary.none') }}</p>
                <div v-for="balance in summary.balances" :key="balance.currency" class="mt-4">
                    <h3 class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-900">
                        {{ balance.currency }}
                        <span
                            v-if="summary.payoutCurrency && summary.payoutCurrency !== balance.currency"
                            class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-700"
                        >{{ t('organizations.revenue.summary.not_payout_currency') }}</span>
                    </h3>
                    <dl class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-5">
                        <div v-for="item in BALANCES" :key="item.key" class="min-w-0 rounded-md border border-gray-200 p-3">
                            <dt class="text-xs text-gray-600">{{ item.label(balance) }}</dt>
                            <dd class="mt-1 font-semibold text-gray-900 [overflow-wrap:anywhere]" :class="{ 'text-lg': item.key === 'available' }">{{ formatMoney(balance[item.key], balance.currency) }}</dd>
                        </div>
                    </dl>
                </div>
            </PageSection>

            <!-- SCRUM-567: only when there is some -- a real server never shows it. -->
            <PageSection v-if="simulatedBalances.length" :title="t('organizations.revenue.simulated.title')">
                <p class="text-sm text-gray-600">{{ t('organizations.revenue.simulated.intro') }}</p>

                <div v-for="balance in simulatedBalances" :key="balance.currency" class="mt-4">
                    <h3 class="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-900">
                        {{ balance.currency }}
                        <SimulatedBadge :label="t('organizations.revenue.simulated.earning')" />
                    </h3>
                    <dl class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-5">
                        <div v-for="item in BALANCES" :key="item.key" class="min-w-0 rounded-md border border-dashed border-violet-300 bg-violet-50 p-3">
                            <dt class="text-xs text-violet-900">{{ item.label(balance, true) }}</dt>
                            <dd class="mt-1 font-semibold text-gray-900 [overflow-wrap:anywhere]" :class="{ 'text-lg': item.key === 'available' }">{{ formatMoney(balance[item.key], balance.currency) }}</dd>
                        </div>
                    </dl>
                </div>
            </PageSection>

            <Card as="form" :aria-label="t('organizations.revenue.filters.title')" @submit.prevent="apply">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2" :class="{ 'lg:grid-cols-4': !isPayouts, 'lg:grid-cols-3': isPayouts }">
                    <div>
                        <InputLabel :for="ids.from" :value="t('organizations.revenue.filters.from')" />
                        <TextInput :id="ids.from" v-model="form.from" :type="isPayouts ? 'date' : 'month'" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="errors.from" />
                    </div>
                    <div>
                        <InputLabel :for="ids.to" :value="t('organizations.revenue.filters.to')" />
                        <TextInput :id="ids.to" v-model="form.to" :type="isPayouts ? 'date' : 'month'" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="errors.to" />
                    </div>
                    <div>
                        <InputLabel :for="ids.status" :value="t('organizations.revenue.filters.status')" />
                        <select :id="ids.status" v-model="form.status" class="mt-1 block w-full min-h-[44px] rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ t('organizations.revenue.filters.any_status') }}</option>
                            <option v-for="status in statuses" :key="status" :value="status">{{ statusLabel(status) }}</option>
                        </select>
                        <InputError class="mt-1" :message="errors.status" />
                    </div>
                    <div v-if="!isPayouts">
                        <InputLabel :for="ids.counsellor" :value="t('organizations.revenue.filters.counsellor')" />
                        <select :id="ids.counsellor" v-model="form.counsellor" class="mt-1 block w-full min-h-[44px] rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ t('organizations.revenue.filters.any_counsellor') }}</option>
                            <option v-for="counsellor in counsellors" :key="counsellor.id" :value="String(counsellor.id)">{{ counsellor.name }}</option>
                        </select>
                        <InputError class="mt-1" :message="errors.counsellor" />
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <PrimaryButton type="submit" :busy="loading">{{ t('organizations.revenue.filters.apply') }}</PrimaryButton>
                    <SecondaryButton v-if="filtered" :disabled="loading" @click="clear">{{ t('organizations.revenue.filters.clear') }}</SecondaryButton>
                </div>
            </Card>

            <nav :aria-label="t('organizations.revenue.tabs')">
                <ul class="flex gap-2">
                    <li v-for="tab in [KIND_EARNINGS, KIND_PAYOUTS]" :key="tab">
                        <Link
                            :href="tabUrl(tab)"
                            preserve-scroll
                            :aria-current="kind === tab ? 'page' : undefined"
                            class="inline-flex min-h-[44px] items-center rounded-md border px-4 text-sm font-medium focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            :class="kind === tab ? 'border-gray-800 bg-gray-800 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'"
                        >{{ tab === KIND_PAYOUTS ? t('organizations.revenue.payouts_tab') : t('organizations.revenue.earnings_tab') }}</Link>
                    </li>
                </ul>
            </nav>

            <p v-if="!isPayouts" class="text-xs text-gray-600">{{ t('organizations.revenue.earnings.note') }}</p>

            <p v-if="pastEnd" class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700 shadow-sm sm:p-6" role="status">
                {{ t('organizations.revenue.past_end') }}
                <Link :href="firstPageUrl" class="ml-1 inline-flex min-h-[44px] items-center font-medium text-blue-600 underline hover:text-blue-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded">{{ t('organizations.revenue.first_page') }}</Link>
            </p>
            <p v-else-if="!rows.data?.length" class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700 shadow-sm sm:p-6" role="status">
                {{ emptyText }}
            </p>

            <ul
                v-else-if="!isPayouts"
                :id="ids.list"
                role="list"
                :aria-label="t('organizations.revenue.earnings.label')"
                :aria-busy="loading ? 'true' : 'false'"
                class="space-y-3"
            >
                <Card v-for="row in rows.data" :key="`${row.month}-${row.counsellor.id}-${row.currency}-${row.status}-${row.shareBps}-${row.isSimulated ? 'sim' : 'real'}`" as="li" class="text-sm text-gray-700">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="min-w-0 font-medium text-gray-900 [overflow-wrap:anywhere]">
                            {{ row.counsellor.name ?? t('organizations.revenue.earnings.unknown_counsellor') }}
                            <span class="block text-xs font-normal text-gray-600">{{ month(row.month) }}</span>
                        </p>
                        <span class="flex shrink-0 flex-wrap items-center gap-1">
                            <SimulatedBadge v-if="row.isSimulated" :label="t('organizations.revenue.simulated.earning')" />
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusTone(row.status)">
                                <span class="sr-only">{{ t('organizations.revenue.earnings.status') }}: </span>{{ statusLabel(row.status, KIND_EARNINGS) }}
                            </span>
                        </span>
                    </div>
                    <dl class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.earnings.count') }}</dt>
                            <dd>{{ row.shares }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.earnings.share') }}</dt>
                            <dd>{{ share(row.shareBps) }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.earnings.base') }}</dt>
                            <dd class="[overflow-wrap:anywhere]">{{ formatMoney(row.baseTotal, row.currency) }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.earnings.amount') }}</dt>
                            <dd class="font-semibold text-gray-900 [overflow-wrap:anywhere]">{{ formatMoney(row.amountTotal, row.currency) }}</dd>
                        </div>
                    </dl>
                </Card>
            </ul>

            <ul
                v-else
                :id="ids.list"
                role="list"
                :aria-label="t('organizations.revenue.payouts.label')"
                :aria-busy="loading ? 'true' : 'false'"
                class="space-y-3"
            >
                <Card v-for="row in rows.data" :key="row.id" as="li" class="text-sm text-gray-700">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="min-w-0 font-semibold text-gray-900 [overflow-wrap:anywhere]">
                            <span class="sr-only">{{ t('organizations.revenue.payouts.amount') }}: </span>{{ formatMoney(row.amount, row.currency) }}
                        </p>
                        <span class="flex shrink-0 flex-wrap items-center gap-1">
                            <SimulatedBadge v-if="row.isSimulated" :label="t('organizations.revenue.simulated.payout')" />
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusTone(row.status)">
                                <span class="sr-only">{{ t('organizations.revenue.payouts.status') }}: </span>{{ statusLabel(row.status, KIND_PAYOUTS) }}
                            </span>
                        </span>
                    </div>
                    <dl class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.payouts.date') }}</dt>
                            <dd>{{ day(row.createdAt) }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.payouts.updated') }}</dt>
                            <dd>{{ day(row.updatedAt) }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-gray-500">{{ t('organizations.revenue.payouts.reference') }}</dt>
                            <dd class="font-mono text-xs [overflow-wrap:anywhere]">{{ row.reference }}</dd>
                        </div>
                    </dl>
                    <div v-if="row.failure" class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-red-900">
                        <p class="text-xs font-semibold">{{ t('organizations.revenue.payouts.why') }}</p>
                        <p class="mt-1">{{ FAILURE[failureCode(row.failure)]() }}</p>
                    </div>
                </Card>
            </ul>

            <Pagination
                v-if="rows.meta"
                :meta="rows.meta"
                :label="isPayouts ? t('organizations.revenue.payouts.label') : t('organizations.revenue.earnings.label')"
                @navigate="(url) => url && visit(url)"
            />
        </div>
    </AuthenticatedLayout>
</template>
