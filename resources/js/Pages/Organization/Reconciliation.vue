<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Card from '@/Components/Card.vue';
import Pagination from '@/Components/Pagination.vue';
import CommissionFreeNotice from '@/Components/CommissionFreeNotice.vue';
import FeeWaivedBadge from '@/Components/FeeWaivedBadge.vue';
import AdminTable from '@/Components/Admin/AdminTable.vue';
import AdminRow from '@/Components/Admin/AdminRow.vue';
import AdminCell from '@/Components/Admin/AdminCell.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import ReconciliationRefunds from '@/Components/ReconciliationRefunds.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, useId } from 'vue';
import useFormat from '@/Composables/useFormat';
import { hasReconciliationFilters, invoiceStatus, payoutStatus, reconciliationFiltersQuery, transactionStatus } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';

// TT-7.3b-j/SCRUM-241: mirrors Admin/Payouts.vue's own dedicated-page-with-audit-table structure
// (TT-7.6e) -- a fresh page tree, not another tab on Organization/Show.vue, since this is its own
// read-only reporting surface, not an editable org-profile section.
// SCRUM-520: both tables reflow into labelled cards on phones (the AdminTable layout), statuses read as words with a
// one-line explanation, an invoice's sessions open from a real button, and a suspension says how to get out of it.
// SCRUM-533: filters (dates, status, counsellor -- a visit to this page, so the lists, their paging, the totals and the
// CSV links all use them), per-currency totals, a member column (never a name -- the server words it), a refunds and
// reversals column, a CSV per list and a PDF per settled invoice. Below md every row is a stacked card (AdminTable).
// SCRUM-566 (SCRUM-561): records made while payments were simulated are a section of their own (simulatedRecords: its
// own totals and lists, paged with `simulated=1`), labelled, after the real one -- never in the real totals. The same
// totals and tables render both sections; the CSV downloads carry both, the simulated rows in their own section.

const props = defineProps({
    organization: {
        type: Object,
        required: true,
    },
    financedTransactions: {
        type: Object,
        required: true,
    },
    retainerInvoices: {
        type: Object,
        required: true,
    },
    // TT-7.10b/SCRUM-468: a platform-wide commission-free period running or coming up ({ startsAt, endsAt }).
    commissionFreeNotice: {
        type: Object,
        default: null,
    },
    // SCRUM-533: the filters in force ({ from, to, status, counsellor }, only those given).
    filters: {
        type: Object,
        default: () => ({}),
    },
    // The status codes the filter offers (OrganizationReconciliationStatusEnum).
    statuses: {
        type: Array,
        default: () => [],
    },
    // The counsellors this organisation's ledger names: [{ id, name }].
    counsellors: {
        type: Array,
        default: () => [],
    },
    // One entry per currency: { currency, payPerUse, retainer, refunded, net } (minor units).
    totals: {
        type: Array,
        default: () => [],
    },
    // SCRUM-566: { financedTransactions, retainerInvoices, totals } for the simulated records, or null when there are none.
    simulatedRecords: {
        type: Object,
        default: null,
    },
})

const { formatDate: formatDateIn, formatMoneyOrDash: formatMoney } = useFormat()
const page = usePage()
const errors = computed(() => page.props.errors ?? {})

// SCRUM-533: the filter form -- applying it visits this page with the filters as its query.
const ids = { from: useId(), to: useId(), status: useId(), counsellor: useId() }
const form = ref(formFrom(props.filters))
const applying = ref(false)
const filtered = computed(() => hasReconciliationFilters(props.filters))
const query = computed(() => reconciliationFiltersQuery(props.filters))

function formFrom(filters) {
    return { from: filters?.from ?? '', to: filters?.to ?? '', status: filters?.status ?? '', counsellor: filters?.counsellor ?? '' }
}

function visitWith(data) {
    router.get(route('organizations.reconciliation', { organizationId: props.organization.id }), data, {
        preserveScroll: true,
        onStart: () => { applying.value = true },
        onFinish: () => { applying.value = false },
    })
}

const applyFilters = () => visitWith(reconciliationFiltersQuery(form.value))
const clearFilters = () => visitWith({})

// Literal keys (greppable -- tests/js/i18n.test.mjs).
const STATUS_FILTER_TEXT = {
    paid: () => t('organizations.reconciliation.filters.status_paid'),
    in_progress: () => t('organizations.reconciliation.filters.status_in_progress'),
    failed: () => t('organizations.reconciliation.filters.status_failed'),
}
const statusFilterText = (code) => (STATUS_FILTER_TEXT[code] ?? (() => code))()

// The exports, for the filters in force. Both lists' "Download CSV" links look like a secondary button.
const CSV_LINK_CLASS = 'inline-flex min-h-[44px] shrink-0 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1'
const csvUrl = (section) => route('organizations.reconciliation.export', { organizationId: props.organization.id, section, ...query.value })
const pdfUrl = (invoice) => route('organizations.reconciliation.invoice_pdf', { organizationId: props.organization.id, invoiceId: invoice.id })

// The page's sections -- the real records, then (if any) the simulated ones -- each with its own totals and lists.
function sectionFrom(key, simulated, source) {
    return reactive({
        key,
        simulated,
        totals: source.totals ?? [],
        transactions: { data: [...source.financedTransactions.data], meta: source.financedTransactions.meta },
        invoices: { data: [...source.retainerInvoices.data], meta: source.retainerInvoices.meta },
        loadingTransactions: false,
        loadingInvoices: false,
    })
}

const sections = [
    sectionFrom('real', false, props),
    ...(props.simulatedRecords ? [sectionFrom('simulated', true, props.simulatedRecords)] : []),
]
const expandedInvoiceIds = ref([])

// The same order as each row's cells (the short ones pair up on a phone). The CSV has these columns too
// (OrganizationReconciliationCsv::CHARGE_COLUMNS / INVOICE_COLUMNS) -- change both together.
const transactionColumns = [
    { label: t('organizations.reconciliation.column_date') },
    { label: t('organizations.reconciliation.column_member') },
    { label: t('organizations.reconciliation.column_engagement') },
    { label: t('organizations.reconciliation.column_counsellor') },
    { label: t('organizations.reconciliation.column_total') },
    { label: t('organizations.reconciliation.column_share') },
    { label: t('organizations.reconciliation.column_fee') },
    { label: t('organizations.reconciliation.column_refunds') },
    { label: t('organizations.reconciliation.column_payout') },
    { label: t('organizations.reconciliation.column_status') },
]

const invoiceColumns = [
    { label: t('organizations.reconciliation.column_period') },
    { label: t('organizations.reconciliation.column_members') },
    { label: t('organizations.reconciliation.column_amount') },
    { label: t('organizations.reconciliation.column_refunds') },
    { label: t('organizations.reconciliation.column_status') },
    { label: t('organizations.reconciliation.column_sessions'), srOnly: true, class: 'text-right' },
]

function formatDate(value) {
    return value ? formatDateIn(value) : '--'
}

// Each status's words: a label and one line saying what it means (codes from Support/organizationStatus.js).
const TRANSACTION_STATUS = {
    pending: () => [t('organizations.reconciliation.transaction.pending'), t('organizations.reconciliation.transaction.pending_help')],
    paid: () => [t('organizations.reconciliation.transaction.paid'), t('organizations.reconciliation.transaction.paid_help')],
    failed: () => [t('organizations.reconciliation.transaction.failed'), t('organizations.reconciliation.transaction.failed_help')],
    abandoned: () => [t('organizations.reconciliation.transaction.abandoned'), t('organizations.reconciliation.transaction.abandoned_help')],
    price_changed: () => [t('organizations.reconciliation.transaction.price_changed'), t('organizations.reconciliation.transaction.price_changed_help')],
    already_paid: () => [t('organizations.reconciliation.transaction.already_paid'), t('organizations.reconciliation.transaction.already_paid_help')],
    unknown: () => [t('organizations.reconciliation.unknown'), ''],
}

const PAYOUT_STATUS = {
    not_paid_out: () => [t('organizations.reconciliation.payout.not_paid_out'), t('organizations.reconciliation.payout.not_paid_out_help')],
    starting: () => [t('organizations.reconciliation.payout.starting'), t('organizations.reconciliation.payout.starting_help')],
    in_progress: () => [t('organizations.reconciliation.payout.in_progress'), t('organizations.reconciliation.payout.in_progress_help')],
    paid_out: () => [t('organizations.reconciliation.payout.paid_out'), t('organizations.reconciliation.payout.paid_out_help')],
    failed: () => [t('organizations.reconciliation.payout.failed'), t('organizations.reconciliation.payout.failed_help')],
    partly: () => [t('organizations.reconciliation.payout.partly'), t('organizations.reconciliation.payout.partly_help')],
    unknown: () => [t('organizations.reconciliation.unknown'), ''],
}

const INVOICE_STATUS = {
    open: () => [t('organizations.reconciliation.invoice.open'), t('organizations.reconciliation.invoice.open_help')],
    charging: () => [t('organizations.reconciliation.invoice.charging'), t('organizations.reconciliation.invoice.charging_help')],
    paid: () => [t('organizations.reconciliation.invoice.paid'), t('organizations.reconciliation.invoice.paid_help')],
    failed: () => [t('organizations.reconciliation.invoice.failed'), t('organizations.reconciliation.invoice.failed_help')],
    unknown: () => [t('organizations.reconciliation.unknown'), ''],
}

const words = (table, code) => (table[code] ?? table.unknown)()
// A status's one-line meaning -- in the simulated section, always that no money moved ("Charged to your card" isn't).
const help = (section, table, code) => (section.simulated ? t('organizations.reconciliation.simulated.help') : words(table, code)[1])

// One list of a section (`transactions` or `invoices`) to the page at `url` (its paging links carry the section).
async function goToPage(section, list, url) {
    if (!url) return
    const loading = list === 'transactions' ? 'loadingTransactions' : 'loadingInvoices'
    section[loading] = true

    await axios.get(url)
        .then((res) => {
            section[list].data = res.data.data
            section[list].meta = res.data.meta
        })
        .finally(() => {
            section[loading] = false
        })
}

const isExpanded = (invoiceId) => expandedInvoiceIds.value.includes(invoiceId)

function toggleInvoice(invoiceId) {
    expandedInvoiceIds.value = isExpanded(invoiceId)
        ? expandedInvoiceIds.value.filter((id) => id !== invoiceId)
        : [...expandedInvoiceIds.value, invoiceId]
}

// SCRUM-566: a settled simulated invoice was never paid -- it reads "Simulated invoice: nothing to pay".
function invoiceStatusLabel(invoice) {
    const code = invoiceStatus(invoice.status)

    return invoice.isSimulated && code === 'paid'
        ? t('organizations.reconciliation.simulated.nothing_to_pay')
        : words(INVOICE_STATUS, code)[0]
}

function invoiceStatusClass(code) {
    return {
        'text-green-700': code === 'paid',
        'text-red-700': code === 'failed',
        'text-blue-700': code === 'charging',
        'text-gray-700': code === 'open',
    }
}
</script>

<template>
    <Head :title="t('organizations.reconciliation.title')" />

    <AuthenticatedLayout>
        <div class="my-8 w-full sm:w-[90%] md:w-[75%] mx-auto px-4 sm:px-0 space-y-8">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="min-w-0">
                    <h1 class="text-2xl font-bold text-gray-900 break-words">{{ t('organizations.reconciliation.heading', { name: organization.name }) }}</h1>
                    <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                </div>
                <Link :href="route('organizations.dashboard', { organizationId: organization.id })" class="text-sm text-blue-600 hover:underline">{{ t('organizations.back_to_dashboard') }}</Link>
            </div>

            <!-- SCRUM-520: a way out -- the payment method, and what happens after (a platform admin retries the failed
                 invoice and lifts the suspension; an organisation can't retry it itself). -->
            <section v-if="organization.isBillingSuspended" class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-4" aria-labelledby="billing-suspended-title">
                <h2 id="billing-suspended-title" class="font-semibold">{{ t('organizations.reconciliation.suspended.title') }}</h2>
                <p class="text-sm mt-1">
                    {{ t('organizations.reconciliation.suspended.body', { date: formatDate(organization.billingSuspendedAt) }) }}
                </p>
                <p class="text-sm mt-2 font-medium">{{ t('organizations.reconciliation.suspended.way_out') }}</p>
                <ol class="text-sm mt-1 list-decimal pl-5 space-y-1">
                    <li>
                        <Link :href="route('organizations.payment_instrument', { organizationId: organization.id })" class="font-semibold underline hover:text-red-900">
                            {{ t('organizations.reconciliation.suspended.step_payment_method') }}
                        </Link>
                    </li>
                    <li>{{ t('organizations.reconciliation.suspended.step_retry') }}</li>
                </ol>
            </section>

            <CommissionFreeNotice :notice="commissionFreeNotice" />

            <!-- SCRUM-533: filters -- the lists, their paging, the totals and the CSV links all follow them. -->
            <Card as="form" :aria-label="t('organizations.reconciliation.filters.title')" @submit.prevent="applyFilters">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <InputLabel :for="ids.from" :value="t('organizations.reconciliation.filters.from')" />
                        <TextInput :id="ids.from" v-model="form.from" type="date" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="errors.from" />
                    </div>
                    <div>
                        <InputLabel :for="ids.to" :value="t('organizations.reconciliation.filters.to')" />
                        <TextInput :id="ids.to" v-model="form.to" type="date" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="errors.to" />
                    </div>
                    <div>
                        <InputLabel :for="ids.status" :value="t('organizations.reconciliation.filters.status')" />
                        <select :id="ids.status" v-model="form.status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ t('organizations.reconciliation.filters.any_status') }}</option>
                            <option v-for="status in statuses" :key="status" :value="status">{{ statusFilterText(status) }}</option>
                        </select>
                        <InputError class="mt-1" :message="errors.status" />
                    </div>
                    <div>
                        <InputLabel :for="ids.counsellor" :value="t('organizations.reconciliation.filters.counsellor')" />
                        <select :id="ids.counsellor" v-model="form.counsellor" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">{{ t('organizations.reconciliation.filters.any_counsellor') }}</option>
                            <option v-for="counsellor in counsellors" :key="counsellor.id" :value="String(counsellor.id)">{{ counsellor.name }}</option>
                        </select>
                        <InputError class="mt-1" :message="errors.counsellor" />
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap gap-3">
                    <PrimaryButton type="submit" :busy="applying">{{ t('organizations.reconciliation.filters.apply') }}</PrimaryButton>
                    <SecondaryButton v-if="filtered" :disabled="applying" @click="clearFilters">{{ t('organizations.reconciliation.filters.clear') }}</SecondaryButton>
                </div>
            </Card>

            <p v-if="errors.export" role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ errors.export }}</p>

            <template v-for="section in sections" :key="section.key">
                <!-- SCRUM-566: the simulated records' own section, labelled, after the real one. -->
                <section
                    v-if="section.simulated"
                    class="rounded-lg border border-dashed border-violet-400 bg-violet-50 p-4 text-violet-900"
                    aria-labelledby="reconciliation-simulated-title"
                >
                    <h2 id="reconciliation-simulated-title" class="flex flex-wrap items-center gap-2 text-lg font-semibold">
                        {{ t('organizations.reconciliation.simulated.title') }}
                        <SimulatedBadge />
                    </h2>
                    <p class="mt-1 text-sm">{{ t('organizations.reconciliation.simulated.intro') }}</p>
                </section>

                <!-- SCRUM-533: totals for the filters, one block per currency. -->
                <Card as="section" :aria-labelledby="`reconciliation-totals-title-${section.key}`">
                    <h2 :id="`reconciliation-totals-title-${section.key}`" class="text-lg font-medium text-gray-900">
                        {{ section.simulated ? t('organizations.reconciliation.simulated.totals_title') : t('organizations.reconciliation.totals.title') }}
                        <SimulatedBadge v-if="section.simulated" class="ml-2 align-middle" />
                    </h2>
                    <p class="mt-1 text-sm text-gray-600">{{ section.simulated ? t('organizations.reconciliation.simulated.totals_intro') : t('organizations.reconciliation.totals.intro') }}</p>

                    <p v-if="!section.totals.length" class="mt-4 text-sm text-gray-500">{{ t('organizations.reconciliation.totals.empty') }}</p>
                    <div v-for="total in section.totals" v-else :key="total.currency" class="mt-4 rounded-md border border-gray-200 p-4">
                        <h3 class="text-sm font-semibold text-gray-900">{{ t('organizations.reconciliation.totals.currency', { currency: total.currency }) }}</h3>
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-3 text-sm sm:grid-cols-4">
                            <div class="min-w-0">
                                <dt class="text-xs text-gray-500">{{ t('organizations.reconciliation.totals.pay_per_use') }}</dt>
                                <dd class="font-medium text-gray-900 break-words">{{ formatMoney(total.payPerUse, total.currency) }}</dd>
                            </div>
                            <div class="min-w-0">
                                <dt class="text-xs text-gray-500">{{ t('organizations.reconciliation.totals.retainer') }}</dt>
                                <dd class="font-medium text-gray-900 break-words">{{ formatMoney(total.retainer, total.currency) }}</dd>
                            </div>
                            <div class="min-w-0">
                                <dt class="text-xs text-gray-500">{{ t('organizations.reconciliation.totals.refunded') }}</dt>
                                <dd class="font-medium text-gray-900 break-words">{{ formatMoney(total.refunded, total.currency) }}</dd>
                            </div>
                            <div class="min-w-0">
                                <dt class="text-xs text-gray-500">{{ t('organizations.reconciliation.totals.net') }}</dt>
                                <dd class="font-semibold text-gray-900 break-words">{{ formatMoney(total.net, total.currency) }}</dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Pay-Per-Use Financed Transactions -->
                <Card>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-lg font-medium text-gray-900">
                                {{ t('organizations.reconciliation.financed_title') }}
                                <SimulatedBadge v-if="section.simulated" class="ml-2 align-middle" />
                            </h2>
                            <p class="mt-1 text-sm text-gray-600">{{ t('organizations.reconciliation.financed_intro') }}</p>
                        </div>
                        <a
                            v-if="!section.simulated"
                            :href="csvUrl('charges')"
                            :aria-label="t('organizations.reconciliation.export.charges_label')"
                            :class="CSV_LINK_CLASS"
                        >{{ t('organizations.reconciliation.export.csv') }}</a>
                    </div>

                    <div class="mt-4">
                        <div v-if="section.loadingTransactions" class="text-center py-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>

                        <AdminTable
                            v-else
                            :columns="transactionColumns"
                            :caption="t('organizations.reconciliation.financed_title')"
                            :empty="!section.transactions.data.length"
                            :empty-text="filtered ? t('organizations.reconciliation.filters.filtered_empty') : t('organizations.reconciliation.financed_empty')"
                        >
                            <AdminRow v-for="transaction in section.transactions.data" :key="transaction.id">
                                <AdminCell half :label="t('organizations.reconciliation.column_date')">{{ formatDate(transaction.createdAt) }}</AdminCell>
                                <AdminCell half :label="t('organizations.reconciliation.column_member')">{{ transaction.memberLabel ?? '--' }}</AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_engagement')">
                                    <span class="font-medium text-gray-900 [overflow-wrap:anywhere]">{{ transaction.subjectLabel ?? '--' }}</span>
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_counsellor')">
                                    <span class="[overflow-wrap:anywhere]">{{ transaction.counsellorName ?? '--' }}</span>
                                </AdminCell>
                                <AdminCell half :label="t('organizations.reconciliation.column_total')">{{ formatMoney(transaction.amount, transaction.currency) }}</AdminCell>
                                <AdminCell half :label="t('organizations.reconciliation.column_share')">{{ formatMoney(transaction.counsellorShare, transaction.currency) }}</AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_fee')">
                                    {{ formatMoney(transaction.platformFee, transaction.currency) }}
                                    <FeeWaivedBadge
                                        v-if="transaction.feeWaived"
                                        class="ml-1"
                                        :label="t('organizations.reconciliation.waived')"
                                        :amount="transaction.waivedFeeAmount"
                                        :currency="transaction.currency"
                                    />
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_refunds')">
                                    <ReconciliationRefunds :refunds="transaction.refunds ?? []" :outcome="transaction.refundOutcome" :currency="transaction.currency" />
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_payout')">
                                    <div class="font-medium">{{ words(PAYOUT_STATUS, payoutStatus(transaction.payoutStatus))[0] }}</div>
                                    <div class="text-xs text-gray-600">{{ help(section, PAYOUT_STATUS, payoutStatus(transaction.payoutStatus)) }}</div>
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_status')">
                                    <div class="font-medium">{{ words(TRANSACTION_STATUS, transactionStatus(transaction.status))[0] }}</div>
                                    <div class="text-xs text-gray-600">{{ help(section, TRANSACTION_STATUS, transactionStatus(transaction.status)) }}</div>
                                </AdminCell>
                            </AdminRow>
                        </AdminTable>

                        <Pagination :meta="section.transactions.meta" @navigate="(url) => goToPage(section, 'transactions', url)" />
                        <p class="mt-3 text-xs text-gray-500">{{ section.simulated ? t('organizations.reconciliation.simulated.csv_note') : t('organizations.reconciliation.export.note') }}</p>
                    </div>
                </Card>

                <!-- Retainer Invoices -->
                <Card>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-lg font-medium text-gray-900">
                                {{ t('organizations.reconciliation.invoices_title') }}
                                <SimulatedBadge v-if="section.simulated" class="ml-2 align-middle" />
                            </h2>
                            <p class="mt-1 text-sm text-gray-600">{{ t('organizations.reconciliation.invoices_intro') }}</p>
                            <p v-if="filters.counsellor" class="mt-1 text-sm text-gray-600">{{ t('organizations.reconciliation.lines_filtered') }}</p>
                        </div>
                        <a
                            v-if="!section.simulated"
                            :href="csvUrl('invoices')"
                            :aria-label="t('organizations.reconciliation.export.invoices_label')"
                            :class="CSV_LINK_CLASS"
                        >{{ t('organizations.reconciliation.export.csv') }}</a>
                    </div>

                    <div class="mt-4">
                        <div v-if="section.loadingInvoices" class="text-center py-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>

                        <AdminTable
                            v-else
                            :columns="invoiceColumns"
                            :caption="t('organizations.reconciliation.invoices_title')"
                            :empty="!section.invoices.data.length"
                            :empty-text="filtered ? t('organizations.reconciliation.filters.filtered_empty') : t('organizations.reconciliation.invoices_empty')"
                        >
                            <template v-for="invoice in section.invoices.data" :key="invoice.id">
                                <AdminRow>
                                    <AdminCell :label="t('organizations.reconciliation.column_period')">
                                        <span class="font-medium text-gray-900">{{ t('organizations.reconciliation.period', { start: formatDate(invoice.periodStart), end: formatDate(invoice.periodEnd) }) }}</span>
                                    </AdminCell>
                                    <AdminCell half :label="t('organizations.reconciliation.column_members')">{{ invoice.memberLabel ?? '--' }}</AdminCell>
                                    <AdminCell half :label="t('organizations.reconciliation.column_amount')">
                                        {{ formatMoney(invoice.amount ?? invoice.accruedAmount, invoice.currency) }}
                                        <span v-if="invoice.amount == null" class="text-xs text-gray-500 ml-1">{{ t('organizations.reconciliation.accrued_so_far') }}</span>
                                    </AdminCell>
                                    <AdminCell :label="t('organizations.reconciliation.column_refunds')">
                                        <ReconciliationRefunds :refunds="invoice.refunds ?? []" :outcome="invoice.refundOutcome" :currency="invoice.currency" />
                                    </AdminCell>
                                    <AdminCell :label="t('organizations.reconciliation.column_status')">
                                        <div class="font-medium" :class="invoiceStatusClass(invoiceStatus(invoice.status))">{{ invoiceStatusLabel(invoice) }}</div>
                                        <div class="text-xs text-gray-600">{{ help(section, INVOICE_STATUS, invoiceStatus(invoice.status)) }}</div>
                                    </AdminCell>
                                    <AdminCell actions>
                                        <button
                                            type="button"
                                            class="inline-flex min-h-[44px] items-center gap-1 rounded-md px-2 text-sm font-medium text-blue-700 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                            :aria-expanded="isExpanded(invoice.id) ? 'true' : 'false'"
                                            :aria-controls="`invoice-lines-${invoice.id}`"
                                            @click="() => toggleInvoice(invoice.id)"
                                        >
                                            <span aria-hidden="true">{{ isExpanded(invoice.id) ? '−' : '+' }}</span>
                                            {{ isExpanded(invoice.id) ? t('organizations.reconciliation.hide_sessions') : t('organizations.reconciliation.show_sessions', { count: invoice.lines?.length ?? 0 }) }}
                                        </button>
                                        <a
                                            v-if="invoice.hasPdf"
                                            :href="pdfUrl(invoice)"
                                            :aria-label="t('organizations.reconciliation.export.pdf_label', { period: t('organizations.reconciliation.period', { start: formatDate(invoice.periodStart), end: formatDate(invoice.periodEnd) }) })"
                                            class="inline-flex min-h-[44px] items-center rounded-md px-2 text-sm font-medium text-blue-700 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        >{{ t('organizations.reconciliation.export.pdf') }}</a>
                                    </AdminCell>
                                </AdminRow>
                                <tr v-if="isExpanded(invoice.id)" :id="`invoice-lines-${invoice.id}`" class="block md:table-row bg-gray-50">
                                    <td :colspan="invoiceColumns.length" class="block md:table-cell px-4 py-3">
                                        <ul v-if="invoice.lines?.length" class="divide-y divide-gray-200 text-sm">
                                            <li v-for="line in invoice.lines" :key="line.id" class="grid grid-cols-2 gap-x-4 gap-y-1 py-2 md:grid-cols-5">
                                                <div>
                                                    <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.line_session') }}</span>
                                                    {{ line.sessionLabel ?? '--' }}
                                                </div>
                                                <div>
                                                    <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.column_member') }}</span>
                                                    {{ line.memberLabel ?? '--' }}
                                                </div>
                                                <div class="col-span-2 md:col-span-1 [overflow-wrap:anywhere]">
                                                    <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.column_counsellor') }}</span>
                                                    {{ line.counsellorName ?? '--' }}
                                                </div>
                                                <div>
                                                    <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.line_net') }}</span>
                                                    {{ formatMoney(line.netAmount, line.currency) }}
                                                </div>
                                                <div>
                                                    <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.line_fee') }}</span>
                                                    {{ formatMoney(line.feeAmount, line.currency) }}
                                                    <FeeWaivedBadge
                                                        v-if="line.feeWaived"
                                                        class="ml-1"
                                                        :label="t('organizations.reconciliation.waived')"
                                                        :amount="line.waivedFeeAmount"
                                                        :currency="line.currency"
                                                    />
                                                </div>
                                            </li>
                                        </ul>
                                        <p v-else class="py-2 text-center text-sm text-gray-500">{{ t('organizations.reconciliation.no_lines') }}</p>
                                    </td>
                                </tr>
                            </template>
                        </AdminTable>

                        <Pagination :meta="section.invoices.meta" @navigate="(url) => goToPage(section, 'invoices', url)" />
                    </div>
                </Card>
            </template>
        </div>
    </AuthenticatedLayout>
</template>
