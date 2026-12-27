<script setup>
// SCRUM-532: a counsellor's full earnings and payouts history (CounsellorEarningHistoryController@index), linked from
// the Payouts section of their settings page. The pending balance in every currency, a date filter, a CSV of the list
// (the same fields -- `columns`, sent by the server, are the CSV's own), the earnings (every status) or the payouts,
// each payout showing the earnings it claims. Read-only: withdrawing stays on the settings page.
import { computed, reactive, ref, useId, watch } from 'vue'
import axios from 'axios'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PageSection from '@/Components/PageSection.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import TextInput from '@/Components/TextInput.vue'
import useFormat from '@/Composables/useFormat'
import { columnCell, formChanged, hasDateFilters, historyQuery, KIND_EARNINGS, KIND_PAYOUTS, shownColumns, simulatedNote } from '@/Support/counsellorEarnings'
import { pendingBalanceNote } from '@/Support/counsellorPayouts'
import { t, tChoice } from '@/Support/i18n'

const props = defineProps({
    counsellor: { type: Object, required: true },
    // 'earnings' or 'payouts'.
    kind: { type: String, default: KIND_EARNINGS },
    // A PaymentHistoryRowResource collection: { data, meta, links }.
    rows: { type: Object, required: true },
    // The fields each row shows, in order -- the CSV's columns.
    columns: { type: Array, required: true },
    earningColumns: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    // [{ currency, amount, earnings, withdrawable }], minor units.
    pendingBalances: { type: Array, default: () => [] },
    // SCRUM-565: the same, for rows made while payments were simulated -- shown on their own, never added in.
    simulatedPendingBalances: { type: Array, default: () => [] },
    // SCRUM-544: whether a payout destination exists -- before one does, no balance is "not in your payout currency".
    hasPayoutDestination: { type: Boolean, default: false },
})

// Literal keys (greppable -- tests/js/i18n.test.mjs).
const COLUMN_LABELS = {
    date: () => t('earnings.columns.date'),
    description: () => t('earnings.columns.description'),
    paid_by: () => t('earnings.columns.paid_by'),
    currency: () => t('earnings.columns.currency'),
    gross: () => t('earnings.columns.gross'),
    fee: () => t('earnings.columns.fee'),
    fee_waived: () => t('earnings.columns.fee_waived'),
    organisation_share: () => t('earnings.columns.organisation_share'),
    organisation: () => t('earnings.columns.organisation'),
    net: () => t('earnings.columns.net'),
    reference: () => t('earnings.columns.reference'),
    amount: () => t('earnings.columns.amount'),
    status: () => t('earnings.columns.status'),
    earnings: () => t('earnings.columns.earnings'),
}
const EARNING_STATUS = {
    PENDING: () => t('earnings.status.PENDING'),
    PROCESSING: () => t('earnings.status.PROCESSING'),
    PAID_OUT: () => t('earnings.status.PAID_OUT'),
    FAILED: () => t('earnings.status.FAILED'),
    REVERSED: () => t('earnings.status.REVERSED'),
    unknown: () => t('earnings.status.unknown'),
}
const PAYOUT_STATUS = {
    PENDING: () => t('earnings.payout_status.PENDING'),
    PROCESSING: () => t('earnings.payout_status.PROCESSING'),
    SUCCEEDED: () => t('earnings.payout_status.SUCCEEDED'),
    FAILED: () => t('earnings.payout_status.FAILED'),
    unknown: () => t('earnings.payout_status.unknown'),
}
// SCRUM-565: literal keys, as above.
const SIMULATED_NOTE = {
    earning: () => t('earnings.simulated.earning'),
    payout: () => t('earnings.simulated.payout'),
}
const PAID_BY = {
    client: () => t('earnings.paid_by.client'),
    organisation: () => t('earnings.paid_by.organisation'),
}

const { formatDate, formatMoney } = useFormat()
const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const ids = { from: useId(), to: useId(), list: useId() }
const form = ref(blankForm(props.filters))
const loading = ref(false)

watch(() => props.filters, (filters) => { form.value = blankForm(filters) })

function blankForm(filters) {
    return { from: filters?.from ?? '', to: filters?.to ?? '' }
}

const isPayouts = computed(() => props.kind === KIND_PAYOUTS)
const pageUrl = computed(() => route('counsellor.earnings', { counsellorId: props.counsellor.id }))
const filtered = computed(() => hasDateFilters(props.filters))
// The CSV is of the applied dates: while the form holds others, the link waits for Apply (review: no stale download).
const unapplied = computed(() => formChanged(form.value, props.filters))
const exportUrl = computed(() => route('counsellor.earnings.export', { counsellorId: props.counsellor.id, ...historyQuery(props.filters, props.kind) }))
const tabUrl = (kind) => route('counsellor.earnings', { counsellorId: props.counsellor.id, ...historyQuery(props.filters, kind) })
// The row's title is its description (an earning's "Therapy with ...") or, for a payout, its date; the rest are fields.
const titleColumn = computed(() => (props.columns.includes('description') ? 'description' : 'date'))
// SCRUM-542: an organisation's share (and who took it) only on a row that has one (shownColumns).
const fieldColumns = (columns, title, row, kind = KIND_EARNINGS) => shownColumns(columns, row, kind).filter((column) => column !== title && column !== 'status')

const emptyText = computed(() => {
    if (filtered.value) return t('earnings.empty.filtered')

    return isPayouts.value ? t('earnings.empty.payouts') : t('earnings.empty.earnings')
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
    visit(pageUrl.value, historyQuery(form.value, props.kind))
}

function clear() {
    form.value = blankForm({})
    visit(pageUrl.value, historyQuery({}, props.kind))
}

// The day in UTC -- as the date filter counts days and as the CSV writes them, so a row near midnight shows the same
// day on the page, in the file and in the filter.
function day(value) {
    return formatDate(value, { year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC' })
}

function statusText(cell, kind) {
    return ((kind === KIND_PAYOUTS ? PAYOUT_STATUS : EARNING_STATUS)[cell.value] ?? EARNING_STATUS.unknown)()
}

// A field's text (status is shown as a pill, so it isn't here).
function cellText(cell) {
    switch (cell.type) {
        case 'date': return day(cell.value)
        case 'subject': return cell.value ?? t('earnings.list.unknown_subject')
        case 'paid_by': return PAID_BY[cell.value]()
        case 'money': return formatMoney(cell.minor, cell.currency)
        case 'text': return cell.value
        case 'count': return String(cell.value)
        default: return '--'
    }
}

// A payout's earnings, loaded when it is opened: { open, loading, failed, rows, meta } by payout id.
const expanded = reactive({})

async function loadPayoutEarnings(payout, pageNumber = 1) {
    const state = expanded[payout.id]
    state.loading = true
    state.failed = false

    try {
        const { data } = await axios.get(route('counsellor.payouts.earnings', { counsellorId: props.counsellor.id, payoutId: payout.id }), { params: { page: pageNumber } })
        state.rows = pageNumber === 1 ? data.data : [...state.rows, ...data.data]
        state.meta = data.meta
    } catch {
        state.failed = true
    } finally {
        state.loading = false
    }
}

function togglePayout(payout) {
    if (!expanded[payout.id]) expanded[payout.id] = { open: false, loading: false, failed: false, rows: [], meta: null }

    const state = expanded[payout.id]
    state.open = !state.open
    if (state.open && !state.meta && !state.loading) loadPayoutEarnings(payout)
}

function loadMore(payout) {
    const meta = expanded[payout.id]?.meta
    if (meta && meta.current_page < meta.last_page) loadPayoutEarnings(payout, meta.current_page + 1)
}

const hasMore = (payout) => {
    const meta = expanded[payout.id]?.meta

    return !!meta && meta.current_page < meta.last_page
}

function money(balance) {
    return formatMoney(balance.amount, balance.currency)
}
</script>

<template>
    <Head :title="t('earnings.page.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('earnings.page.title') }}</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto w-full max-w-4xl px-4 space-y-4">
                <Card class="text-sm text-gray-700">
                    <p>{{ t('earnings.page.intro') }}</p>
                    <Link
                        :href="`${route('counsellor.settings', { counsellorId: counsellor.id })}#payouts`"
                        class="mt-2 inline-flex min-h-[44px] items-center font-medium text-indigo-700 underline hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
                    >{{ t('earnings.page.back') }}</Link>
                </Card>

                <PageSection :title="t('earnings.pending.title')">
                    <p class="text-sm text-gray-600">{{ t('earnings.pending.intro') }}</p>
                    <ul v-if="pendingBalances.length" role="list" class="mt-3 divide-y divide-gray-200">
                        <li v-for="balance in pendingBalances" :key="balance.currency" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <span class="font-semibold text-gray-900">{{ money(balance) }}</span>
                            <span class="text-xs text-gray-600">{{ tChoice('earnings.pending.earnings', balance.earnings, { count: balance.earnings }) }}</span>
                            <span
                                v-if="pendingBalanceNote(balance, hasPayoutDestination) === 'withdrawable'"
                                class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800"
                            >{{ t('earnings.pending.withdrawable') }}</span>
                            <span
                                v-else-if="pendingBalanceNote(balance, hasPayoutDestination) === 'not_withdrawable'"
                                class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-700"
                            >{{ t('earnings.pending.not_withdrawable') }}</span>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-sm text-gray-700">{{ t('earnings.pending.none') }}</p>
                </PageSection>

                <!-- SCRUM-565: only when there is one -- a real server never shows it. -->
                <PageSection v-if="simulatedPendingBalances.length" :title="t('earnings.simulated.pending_title')">
                    <p class="text-sm text-gray-600">{{ t('earnings.simulated.pending_intro') }}</p>
                    <ul role="list" class="mt-3 divide-y divide-gray-200">
                        <li v-for="balance in simulatedPendingBalances" :key="balance.currency" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <span class="font-semibold text-gray-900">{{ money(balance) }}</span>
                            <span class="text-xs text-gray-600">{{ tChoice('earnings.pending.earnings', balance.earnings, { count: balance.earnings }) }}</span>
                            <SimulatedBadge :label="t('earnings.simulated.earning')" />
                        </li>
                    </ul>
                </PageSection>

                <Card as="form" :aria-label="t('earnings.filters.title')" @submit.prevent="apply">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel :for="ids.from" :value="t('earnings.filters.from')" />
                            <TextInput :id="ids.from" v-model="form.from" type="date" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="errors.from" />
                        </div>
                        <div>
                            <InputLabel :for="ids.to" :value="t('earnings.filters.to')" />
                            <TextInput :id="ids.to" v-model="form.to" type="date" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="errors.to" />
                        </div>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <PrimaryButton type="submit" :busy="loading">{{ t('earnings.filters.apply') }}</PrimaryButton>
                        <SecondaryButton v-if="filtered" :disabled="loading" @click="clear">{{ t('earnings.filters.clear') }}</SecondaryButton>
                        <a
                            v-if="!unapplied"
                            :href="exportUrl"
                            class="inline-flex min-h-[44px] items-center rounded-md border border-gray-300 bg-white px-4 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                            :aria-describedby="`${ids.list}-download-hint`"
                        >{{ t('earnings.page.download') }}</a>
                    </div>
                    <p :id="`${ids.list}-download-hint`" class="mt-2 text-xs text-gray-600">{{ unapplied ? t('earnings.page.download_apply_first') : t('earnings.page.download_hint') }}</p>
                </Card>

                <nav :aria-label="t('earnings.page.tabs')">
                    <ul class="flex gap-2">
                        <li v-for="tab in [KIND_EARNINGS, KIND_PAYOUTS]" :key="tab">
                            <Link
                                :href="tabUrl(tab)"
                                preserve-scroll
                                :aria-current="kind === tab ? 'page' : undefined"
                                class="inline-flex min-h-[44px] items-center rounded-md border px-4 text-sm font-medium focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                :class="kind === tab ? 'border-gray-800 bg-gray-800 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'"
                            >{{ tab === KIND_PAYOUTS ? t('earnings.page.payouts_tab') : t('earnings.page.earnings_tab') }}</Link>
                        </li>
                    </ul>
                </nav>

                <p v-if="!rows.data?.length" class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700 shadow-sm sm:p-6" role="status">
                    {{ emptyText }}
                </p>

                <ul
                    v-else
                    :id="ids.list"
                    role="list"
                    :aria-label="isPayouts ? t('earnings.list.payouts_label') : t('earnings.list.earnings_label')"
                    :aria-busy="loading ? 'true' : 'false'"
                    class="space-y-3"
                >
                    <Card v-for="row in rows.data" :key="row.id" as="li" class="text-sm text-gray-700">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <p class="min-w-0 font-medium text-gray-900 [overflow-wrap:anywhere]">
                                <span class="sr-only">{{ COLUMN_LABELS[titleColumn]() }}: </span>{{ cellText(columnCell(titleColumn, row, kind)) }}
                            </p>
                            <span class="flex shrink-0 flex-wrap items-center gap-1">
                                <SimulatedBadge v-if="simulatedNote(row, kind)" :label="SIMULATED_NOTE[simulatedNote(row, kind)]()" />
                                <span v-if="columns.includes('status')" class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="columnCell('status', row, kind).tone">
                                    <span class="sr-only">{{ COLUMN_LABELS.status() }}: </span>{{ statusText(columnCell('status', row, kind), kind) }}
                                </span>
                            </span>
                        </div>

                        <dl class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <div v-for="column in fieldColumns(columns, titleColumn, row, kind)" :key="column" class="min-w-0">
                                <dt class="text-xs text-gray-500">{{ COLUMN_LABELS[column]() }}</dt>
                                <dd
                                    class="[overflow-wrap:anywhere]"
                                    :class="{ 'font-semibold text-gray-900': column === 'net' || column === 'amount', 'font-mono text-xs': column === 'reference' }"
                                >{{ cellText(columnCell(column, row, kind)) }}</dd>
                            </div>
                        </dl>

                        <div v-if="isPayouts" class="mt-3">
                            <button
                                type="button"
                                class="inline-flex min-h-[44px] items-center rounded text-sm font-medium text-indigo-700 underline hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                :aria-expanded="expanded[row.id]?.open ? 'true' : 'false'"
                                :aria-controls="`${ids.list}-payout-${row.id}`"
                                @click="togglePayout(row)"
                            >{{ expanded[row.id]?.open ? t('earnings.list.hide_earnings') : t('earnings.list.show_earnings') }}</button>

                            <div v-if="expanded[row.id]?.open" :id="`${ids.list}-payout-${row.id}`" class="mt-2 rounded-md border border-gray-200 bg-gray-50 p-3">
                                <h3 class="text-xs font-semibold text-gray-700">{{ t('earnings.list.payout_earnings') }}</h3>
                                <p v-if="row.status === 'FAILED'" class="mt-1 text-xs text-gray-600">{{ t('earnings.list.payout_earnings_failed_note') }}</p>
                                <p v-if="expanded[row.id].failed" class="mt-2 text-xs text-red-700" role="alert">{{ t('earnings.list.load_failed') }}</p>
                                <p v-else-if="expanded[row.id].meta && !expanded[row.id].rows.length" class="mt-2 text-xs text-gray-600">{{ t('earnings.list.payout_earnings_none') }}</p>
                                <ul role="list" class="mt-2 divide-y divide-gray-200" :aria-busy="expanded[row.id].loading ? 'true' : 'false'">
                                    <li v-for="earning in expanded[row.id].rows" :key="earning.id" class="py-2 text-xs text-gray-700">
                                        <div class="flex flex-wrap items-start justify-between gap-2">
                                            <span class="font-medium text-gray-900 [overflow-wrap:anywhere]">{{ cellText(columnCell('description', earning)) }}</span>
                                            <span class="flex flex-wrap items-center gap-1">
                                                <SimulatedBadge v-if="simulatedNote(earning)" :label="SIMULATED_NOTE[simulatedNote(earning)]()" />
                                                <span class="rounded-full px-2 py-0.5 font-semibold" :class="columnCell('status', earning).tone">{{ statusText(columnCell('status', earning), KIND_EARNINGS) }}</span>
                                            </span>
                                        </div>
                                        <dl class="mt-1 grid grid-cols-2 gap-1 sm:grid-cols-4">
                                            <div v-for="column in fieldColumns(earningColumns, 'description', earning)" :key="column" class="min-w-0">
                                                <dt class="text-gray-500">{{ COLUMN_LABELS[column]() }}</dt>
                                                <dd class="[overflow-wrap:anywhere]">{{ cellText(columnCell(column, earning)) }}</dd>
                                            </div>
                                        </dl>
                                    </li>
                                </ul>
                                <p v-if="expanded[row.id].loading" class="mt-2 text-xs text-gray-600" role="status">{{ t('earnings.list.loading') }}</p>
                                <SecondaryButton
                                    v-if="hasMore(row) || expanded[row.id].failed"
                                    class="mt-2"
                                    :disabled="expanded[row.id].loading"
                                    @click="expanded[row.id].failed ? loadPayoutEarnings(row, (expanded[row.id].meta?.current_page ?? 0) + 1) : loadMore(row)"
                                >{{ expanded[row.id].failed ? t('earnings.list.retry') : t('earnings.list.load_more') }}</SecondaryButton>
                            </div>
                        </div>
                    </Card>
                </ul>

                <Pagination
                    v-if="rows.meta"
                    :meta="rows.meta"
                    :label="isPayouts ? t('earnings.list.payouts_label') : t('earnings.list.earnings_label')"
                    @navigate="(url) => url && visit(url)"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
