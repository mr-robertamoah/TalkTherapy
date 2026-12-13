<script setup>
import Alert from '@/Components/Alert.vue';
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import { searchPage } from '@/Composables/useAdminSearch'
import Pagination from '@/Components/Pagination.vue';
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import useAlert from '@/Composables/useAlert';
import useConfirm, { inertiaAsPromise } from '@/Composables/useConfirm';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
// SCRUM-525: the shared formatting (Support/format.js), English as before -- administration stays English.
import { formatDate as formatDay, formatMoneyOrDash as formatMoney, NO_VALUE } from '@/Support/format.js';

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout });

// TT-7.3b-followup/SCRUM-245: the manual "resolve this" surface SCRUM-238 deliberately left
// unbuilt -- a dedicated page rather than another Admin.vue dispatch-table tab, same reasoning as
// Payouts.vue's own top comment. Platform-admin only: retrying a failed settlement and lifting a
// suspension are both trust decisions made by staff once they've confirmed things out-of-band, not
// self-service for the org's own admin.

const props = defineProps({
    search: { type: String, default: '' },
    organizations: { type: Object, required: true },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

// SCRUM-430: the shared admin table.
const columns = [
    { label: 'Organisation' },
    { label: 'Suspended since' },
    { label: 'Reason' },
    { label: 'Latest failed invoice' },
    { label: 'Payment method' },
    { label: 'Actions', srOnly: true },
]

// SCRUM-527: each row has its own busy state (one shared form used to grey out every row's buttons): which row's
// action is running, as `retry-<id>` / `lift-<id>`.
const busy = reactive({})
const isBusy = (kind, organization) => !!busy[`${kind}-${organization.id}`]
// SCRUM-513: both actions are confirmed; lifting a suspension needs a reason (kept on the organisation).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const formatDate = (value) => formatDay(value) || NO_VALUE

// Resolves with nothing on success, or the message to show in the dialog -- always, even if the visit is cut short.
function submit(key, url, data, done) {
    busy[key] = true

    return inertiaAsPromise(router, url, {
        data,
        preserveScroll: true,
        onSuccess: () => setSuccessAlertData({ message: done }),
        onFinish: () => { delete busy[key] },
    })
}

function askRetrySettlement(organization) {
    const invoice = organization.latestFailedInvoice

    ask({
        title: 'Retry this settlement?',
        message: `A new charge of ${formatMoney(invoice.amount, invoice.currency)} is attempted on ${organization.name}'s payment method on file. Retrying doesn't lift a suspension.`,
        confirmLabel: 'retry settlement',
        variant: 'warning',
    }, () => submit(`retry-${organization.id}`, route('admin.organization_invoices.retry_settlement', { organizationInvoiceId: invoice.id }), {}, 'Settlement retry started.'))
}

function askLiftSuspension(organization) {
    ask({
        title: 'Lift this billing suspension?',
        message: `Members covered by ${organization.name}'s plan can use their sessions again straight away, even if its failed invoice is still unpaid.`,
        confirmLabel: 'lift suspension',
        variant: 'warning',
        reason: 'required',
        reasonLabel: 'Reason for lifting (kept on record)',
    }, (reason) => submit(`lift-${organization.id}`, route('admin.organizations.lift_billing_suspension', { organizationId: organization.id }), { reason }, 'Billing suspension lifted.'))
}

// No separate JSON list endpoint exists for this (low-volume, exception-only) list -- a page
// number is just a full Inertia visit back to this same route, unlike Reconciliation.vue's own
// axios-based "load more" against a dedicated JSON endpoint.
function goToPage(url) {
    if (!url) return
    router.visit(url, { preserveScroll: true })
}

// SCRUM-390: the page's search, kept in the URL with its other filters.
function searchFor(term) {
    searchPage('administrator.organization_billing', term, {})
}
</script>

<template>
    <Head title="Organisation billing" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Organisation billing</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    Organisations suspended for a failed retainer invoice settlement, and organisations with a
                    failed invoice that aren't suspended. Retrying a settlement never automatically lifts a
                    suspension -- review the organisation's standing first.
                </div>
            </div>
            <AdminSearchBox :model-value="search" label="Search by organisation name" @search="searchFor" />

            <div class="space-y-4">
                <AdminTable :columns="columns" caption="Organisations with a billing problem" :empty="organizations.data.length === 0" empty-text="No organisations are billing-suspended or have a failed invoice.">
                    <AdminRow v-for="organization in organizations.data" :key="organization.id">
                        <AdminCell label="Organisation">
                            <!-- SCRUM-526: the organisation's own admin page. -->
                            <Link :href="route('administrator.organizations.show', { organization: organization.id })" class="font-medium text-gray-900 underline underline-offset-2 decoration-gray-300 hover:decoration-gray-700">{{ organization.name }}</Link>
                        </AdminCell>
                        <AdminCell label="Suspended since" half>
                            <template v-if="organization.billingSuspendedAt">{{ formatDate(organization.billingSuspendedAt) }}</template>
                            <span v-else class="text-gray-500">not suspended</span>
                        </AdminCell>
                        <AdminCell label="Reason"><div class="md:max-w-[240px] text-gray-600">{{ organization.billingSuspensionReason ?? '--' }}</div></AdminCell>
                        <AdminCell label="Latest failed invoice">
                            <template v-if="organization.latestFailedInvoice">
                                {{ formatDate(organization.latestFailedInvoice.periodStart) }} &ndash;
                                {{ formatDate(organization.latestFailedInvoice.periodEnd) }}
                                ({{ formatMoney(organization.latestFailedInvoice.amount, organization.latestFailedInvoice.currency) }})
                            </template>
                            <span v-else class="text-gray-400">none</span>
                        </AdminCell>
                        <AdminCell label="Payment method" half>
                            <AdminStatusPill
                                :label="organization.hasPaymentInstrument ? 'on file' : 'missing'"
                                :tone="organization.hasPaymentInstrument ? 'green' : 'red'"
                            />
                        </AdminCell>
                        <AdminCell actions>
                            <AdminActionButton
                                v-if="organization.latestFailedInvoice"
                                tone="primary"
                                :disabled="isBusy('retry', organization)"
                                :aria-label="`Retry the failed settlement for ${organization.name}`"
                                @click="askRetrySettlement(organization)"
                            >Retry settlement</AdminActionButton>
                            <AdminActionButton
                                v-if="organization.billingSuspendedAt"
                                :disabled="isBusy('lift', organization)"
                                :aria-label="`Lift the billing suspension of ${organization.name}`"
                                @click="askLiftSuspension(organization)"
                            >Lift suspension</AdminActionButton>
                        </AdminCell>
                    </AdminRow>
                </AdminTable>

                <Pagination :meta="organizations.meta" @navigate="goToPage" />
            </div>
        </div>
    </div>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
