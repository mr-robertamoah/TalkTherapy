<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Card from '@/Components/Card.vue';
import Pagination from '@/Components/Pagination.vue';
import CommissionFreeNotice from '@/Components/CommissionFreeNotice.vue';
import FeeWaivedBadge from '@/Components/FeeWaivedBadge.vue';
import AdminTable from '@/Components/Admin/AdminTable.vue';
import AdminRow from '@/Components/Admin/AdminRow.vue';
import AdminCell from '@/Components/Admin/AdminCell.vue';
import { Head, Link } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import useFormat from '@/Composables/useFormat';
import { invoiceStatus, payoutStatus, transactionStatus } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';

// TT-7.3b-j/SCRUM-241: mirrors Admin/Payouts.vue's own dedicated-page-with-audit-table structure
// (TT-7.6e) -- a fresh page tree, not another tab on Organization/Show.vue, since this is its own
// read-only reporting surface, not an editable org-profile section.
// SCRUM-520: both tables reflow into labelled cards on phones (the AdminTable layout), statuses read as words with a
// one-line explanation, an invoice's sessions open from a real button, and a suspension says how to get out of it.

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
})

const { formatDate: formatDateIn, formatMoney: formatMoneyIn } = useFormat()

const transactions = reactive({ data: [...props.financedTransactions.data], meta: props.financedTransactions.meta })
const loadingTransactionsPage = ref(false)

const invoices = reactive({ data: [...props.retainerInvoices.data], meta: props.retainerInvoices.meta })
const loadingInvoicesPage = ref(false)
const expandedInvoiceIds = ref([])

const transactionColumns = [
    { label: t('organizations.reconciliation.column_engagement') },
    { label: t('organizations.reconciliation.column_counsellor') },
    { label: t('organizations.reconciliation.column_total') },
    { label: t('organizations.reconciliation.column_share') },
    { label: t('organizations.reconciliation.column_fee') },
    // The same order as each row's cells (the short ones pair up on a phone).
    { label: t('organizations.reconciliation.column_date') },
    { label: t('organizations.reconciliation.column_payout') },
    { label: t('organizations.reconciliation.column_status') },
]

const invoiceColumns = [
    { label: t('organizations.reconciliation.column_period') },
    { label: t('organizations.reconciliation.column_amount') },
    { label: t('organizations.reconciliation.column_status') },
    { label: t('organizations.reconciliation.column_sessions'), srOnly: true, class: 'text-right' },
]

function formatMoney(minorUnitsAmount, currency) {
    if (minorUnitsAmount == null || !currency) return '--'

    return formatMoneyIn(minorUnitsAmount, currency)
}

function formatDate(value) {
    return value ? formatDateIn(value) : '--'
}

// Each status's words: a label and one line saying what it means (codes from Support/organizationStatus.js).
const TRANSACTION_STATUS = {
    pending: () => [t('organizations.reconciliation.transaction.pending'), t('organizations.reconciliation.transaction.pending_help')],
    paid: () => [t('organizations.reconciliation.transaction.paid'), t('organizations.reconciliation.transaction.paid_help')],
    failed: () => [t('organizations.reconciliation.transaction.failed'), t('organizations.reconciliation.transaction.failed_help')],
    abandoned: () => [t('organizations.reconciliation.transaction.abandoned'), t('organizations.reconciliation.transaction.abandoned_help')],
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

async function goToTransactionsPage(url) {
    if (!url) return
    loadingTransactionsPage.value = true

    await axios.get(url)
        .then((res) => {
            transactions.data = res.data.data
            transactions.meta = res.data.meta
        })
        .finally(() => {
            loadingTransactionsPage.value = false
        })
}

async function goToInvoicesPage(url) {
    if (!url) return
    loadingInvoicesPage.value = true

    await axios.get(url)
        .then((res) => {
            invoices.data = res.data.data
            invoices.meta = res.data.meta
        })
        .finally(() => {
            loadingInvoicesPage.value = false
        })
}

const isExpanded = (invoiceId) => expandedInvoiceIds.value.includes(invoiceId)

function toggleInvoice(invoiceId) {
    expandedInvoiceIds.value = isExpanded(invoiceId)
        ? expandedInvoiceIds.value.filter((id) => id !== invoiceId)
        : [...expandedInvoiceIds.value, invoiceId]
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

            <!-- Pay-Per-Use Financed Transactions -->
            <Card>
                <h2 class="text-lg font-medium text-gray-900">{{ t('organizations.reconciliation.financed_title') }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ t('organizations.reconciliation.financed_intro') }}</p>

                <div class="mt-4">
                    <div v-if="loadingTransactionsPage" class="text-center py-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>

                    <AdminTable
                        v-else
                        :columns="transactionColumns"
                        :caption="t('organizations.reconciliation.financed_title')"
                        :empty="!transactions.data.length"
                        :empty-text="t('organizations.reconciliation.financed_empty')"
                    >
                        <AdminRow v-for="transaction in transactions.data" :key="transaction.id">
                            <AdminCell :label="t('organizations.reconciliation.column_engagement')">
                                <span class="font-medium text-gray-900">{{ transaction.subjectLabel ?? '--' }}</span>
                            </AdminCell>
                            <AdminCell :label="t('organizations.reconciliation.column_counsellor')">{{ transaction.counsellorName ?? '--' }}</AdminCell>
                            <AdminCell half :label="t('organizations.reconciliation.column_total')">{{ formatMoney(transaction.amount, transaction.currency) }}</AdminCell>
                            <AdminCell half :label="t('organizations.reconciliation.column_share')">{{ formatMoney(transaction.counsellorShare, transaction.currency) }}</AdminCell>
                            <AdminCell half :label="t('organizations.reconciliation.column_fee')">
                                {{ formatMoney(transaction.platformFee, transaction.currency) }}
                                <FeeWaivedBadge
                                    v-if="transaction.feeWaived"
                                    class="ml-1"
                                    :label="t('organizations.reconciliation.waived')"
                                    :amount="transaction.waivedFeeAmount"
                                    :currency="transaction.currency"
                                />
                            </AdminCell>
                            <AdminCell half :label="t('organizations.reconciliation.column_date')">{{ formatDate(transaction.createdAt) }}</AdminCell>
                            <AdminCell :label="t('organizations.reconciliation.column_payout')">
                                <div class="font-medium">{{ words(PAYOUT_STATUS, payoutStatus(transaction.payoutStatus))[0] }}</div>
                                <div class="text-xs text-gray-600">{{ words(PAYOUT_STATUS, payoutStatus(transaction.payoutStatus))[1] }}</div>
                            </AdminCell>
                            <AdminCell :label="t('organizations.reconciliation.column_status')">
                                <div class="font-medium">{{ words(TRANSACTION_STATUS, transactionStatus(transaction.status))[0] }}</div>
                                <div class="text-xs text-gray-600">{{ words(TRANSACTION_STATUS, transactionStatus(transaction.status))[1] }}</div>
                            </AdminCell>
                        </AdminRow>
                    </AdminTable>

                    <Pagination :meta="transactions.meta" @navigate="goToTransactionsPage" />
                </div>
            </Card>

            <!-- Retainer Invoices -->
            <Card>
                <h2 class="text-lg font-medium text-gray-900">{{ t('organizations.reconciliation.invoices_title') }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ t('organizations.reconciliation.invoices_intro') }}</p>

                <div class="mt-4">
                    <div v-if="loadingInvoicesPage" class="text-center py-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>

                    <AdminTable
                        v-else
                        :columns="invoiceColumns"
                        :caption="t('organizations.reconciliation.invoices_title')"
                        :empty="!invoices.data.length"
                        :empty-text="t('organizations.reconciliation.invoices_empty')"
                    >
                        <template v-for="invoice in invoices.data" :key="invoice.id">
                            <AdminRow>
                                <AdminCell :label="t('organizations.reconciliation.column_period')">
                                    <span class="font-medium text-gray-900">{{ t('organizations.reconciliation.period', { start: formatDate(invoice.periodStart), end: formatDate(invoice.periodEnd) }) }}</span>
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_amount')">
                                    {{ formatMoney(invoice.amount ?? invoice.accruedAmount, invoice.currency) }}
                                    <span v-if="invoice.amount == null" class="text-xs text-gray-500 ml-1">{{ t('organizations.reconciliation.accrued_so_far') }}</span>
                                </AdminCell>
                                <AdminCell :label="t('organizations.reconciliation.column_status')">
                                    <div class="font-medium" :class="invoiceStatusClass(invoiceStatus(invoice.status))">{{ words(INVOICE_STATUS, invoiceStatus(invoice.status))[0] }}</div>
                                    <div class="text-xs text-gray-600">{{ words(INVOICE_STATUS, invoiceStatus(invoice.status))[1] }}</div>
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
                                </AdminCell>
                            </AdminRow>
                            <tr v-if="isExpanded(invoice.id)" :id="`invoice-lines-${invoice.id}`" class="block md:table-row bg-gray-50">
                                <td :colspan="invoiceColumns.length" class="block md:table-cell px-4 py-3">
                                    <ul v-if="invoice.lines?.length" class="divide-y divide-gray-200 text-sm">
                                        <li v-for="line in invoice.lines" :key="line.id" class="grid grid-cols-2 gap-x-4 gap-y-1 py-2 md:grid-cols-4">
                                            <div class="col-span-2 md:col-span-1">
                                                <span class="block text-xs text-gray-500">{{ t('organizations.reconciliation.line_session') }}</span>
                                                {{ line.sessionLabel ?? '--' }}
                                            </div>
                                            <div class="col-span-2 md:col-span-1">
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

                    <Pagination :meta="invoices.meta" @navigate="goToInvoicesPage" />
                </div>
            </Card>
        </div>
    </AuthenticatedLayout>
</template>
