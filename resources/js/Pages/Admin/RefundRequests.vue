<script setup>
import { ref, watch } from 'vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import axios from 'axios'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm from '@/Composables/useConfirm'
import { refreshAdminBadges } from '@/Composables/useAdminBadges'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import { Head, usePage } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'
// SCRUM-525: the shared formatting (Support/format.js), English as before -- administration stays English.
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'
// SCRUM-554: dates in UTC, the days the date filters use (as commission-free periods are shown).
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// TT-7.7c/SCRUM-251: a dedicated page, not another Admin.vue dispatch-table tab (same reasoning
// as Payouts.vue/OrganizationBilling.vue's own top comments). Platform-admin only. Approve/reject
// post directly to the existing generic requests.respond endpoint via raw axios (mirrors
// RequestQueueSection.vue's own precedent) -- that endpoint returns a plain JSON response, not an
// Inertia-compatible one, so useForm() isn't a fit here the way it is on OrganizationBilling.vue.

// SCRUM-554: both lists are pages of 20 -- { data, links, meta, filters, options } (AdminListFilters::toProp()) -- each
// paged and filtered by dates on its own through the URL, reloading only its own prop: the requests by page, from, to;
// the failed refunds by failed_page, failed_from, failed_to. The search (above both) applies to both, and is their name
// filter. Dates are shown in UTC, the days the filters use.
const props = defineProps({
    search: { type: String, default: '' },
    refundRequests: { type: Object, required: true },
    // SCRUM-387: refunds the provider failed (AdminFailedRefundResource), newest first. Nothing retries one, so they
    // are only listed.
    failedRefunds: { type: Object, required: true },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

// SCRUM-568 (SCRUM-561 M6): while payments are simulated on this server (the shared prop), a REAL payment's refund
// can't be approved (RespondToRefundRequestAction refuses it) -- its row says so up front.
const page = usePage()
const realOnHold = (request) => !!page.props.paymentsSimulated && request.transaction && !request.transaction.isSimulated

const requests = ref([...props.refundRequests.data])
const respondingId = ref(null)
// SCRUM-513: approving and rejecting are both confirmed, each with a required reason (kept on the request; a
// rejection's reason is sent to the client).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

// SCRUM-430: the shared admin tables.
const requestColumns = [
    { label: 'Client' },
    { label: 'Transaction' },
    { label: 'Reason' },
    { label: 'Requested' },
    { label: 'Actions', srOnly: true },
]
const failedColumns = [
    { label: 'Client' },
    { label: 'Amount' },
    { label: 'Why it failed' },
    { label: 'Failed' },
    { label: 'Reference' },
]

function clientName(item) {
    return item.from?.fullName ?? item.from?.username ?? '--'
}

const formatDate = (value) => formatUtc(value) || '--'

// Answered: off this list, and the sidebar's badge drops (the server cleared its cached counts).
function removeFromQueue(requestId) {
    requests.value = requests.value.filter((r) => r.id !== requestId)
    refreshAdminBadges({ force: true })
}

function moneyOf(request) {
    return request.transaction ? formatMoney(request.transaction.amount, request.transaction.currency) : 'the payment'
}

function askApprove(request) {
    ask({
        title: t('requests.badge.confirm.approve_refund_title'),
        // SCRUM-568 (SCRUM-561 M6): a simulated payment's refund runs every step, but nothing reaches Paystack.
        message: request.transaction?.isSimulated
            ? `This payment was simulated: approving runs the full refund of ${moneyOf(request)} to ${clientName(request)}, but no money moves and nothing is sent to Paystack. This can't be undone.`
            : `Approving starts a full refund of ${moneyOf(request)} to ${clientName(request)}. This can't be undone.`,
        confirmLabel: t('requests.badge.confirm.approve'),
        reason: 'required',
        reasonLabel: t('requests.badge.confirm.approve_reason'),
    }, (reason) => respond(request, 'accepted', reason, 'Refund request approved.'))
}

function askReject(request) {
    ask({
        title: 'Reject this refund request?',
        message: `${clientName(request)} gets no money back, and the request can't be answered again. They are notified, with your reason.`,
        confirmLabel: t('requests.badge.reject'),
        reason: 'required',
        reasonLabel: 'Why is this being declined? (the client sees this)',
    }, (reason) => respond(request, 'rejected', reason, 'Refund request rejected.'))
}

// Throws on failure: the dialog stays open and shows why.
async function respond(request, response, reason, done) {
    respondingId.value = request.id

    try {
        await axios.post(route('requests.respond', { requestId: request.id }), { response, reason })
        setSuccessAlertData({ message: done })
        removeFromQueue(request.id)
    } finally {
        respondingId.value = null
    }
}

// A new page, search or filter replaces this page's copy of the list.
watch(() => props.refundRequests, (page) => { requests.value = [...page.data] })

// SCRUM-390: the page's search, kept in the URL with the lists' filters. SCRUM-554: it changes both lists, so both
// reload and start again from their first page. `search` is page-wide: the unprefixed list takes no search of its own.
const pageFilters = useAdminListFilters('', { only: ['refundRequests', 'failedRefunds', 'search'] })

// Each list's pager: only the link's page number, merged into the current URL; only that list reloads.
const pendingPager = useAdminListFilters('', { only: ['refundRequests'] })
const failedPager = useAdminListFilters('failed', { only: ['failedRefunds'] })

function searchFor(term) {
    pageFilters.apply({ search: term }, { replace: true, resetPages: ['failed'] })
}
</script>

<template>
    <Head title="Refund requests" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Refund requests</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    Clients awaiting a decision on their refund request, and refunds that failed. Approving does not itself move any
                    money -- that happens once the refund is actually processed.
                </div>
            </div>
            <AdminSearchBox :model-value="search" label="Search by the payer's name or username, or the payment reference" @search="searchFor" />

            <section aria-labelledby="pending-refunds-heading" class="space-y-4">
                <h2 id="pending-refunds-heading" class="text-lg font-medium text-gray-900">Waiting for a decision</h2>
                <AdminFilterBar prop="refundRequests" :list="refundRequests" dates date-label="Asked" label="Refund request filters" />

                <AdminTable :columns="requestColumns" caption="Pending refund requests" :empty="requests.length === 0" :empty-text="hasListFilters(refundRequests.filters) ? 'No pending refund requests match these filters.' : 'No refund requests are currently pending.'">
                    <AdminRow v-for="request in requests" :key="request.id">
                        <AdminCell label="Client"><span class="font-medium text-gray-900">{{ clientName(request) }}</span></AdminCell>
                        <AdminCell label="Transaction">
                            <template v-if="request.transaction">
                                {{ formatMoney(request.transaction.amount, request.transaction.currency) }}
                                <span v-if="request.transaction.subjectName" class="text-gray-500">({{ request.transaction.subjectName }})</span>
                                <div v-if="request.transaction.isSimulated" class="mt-1"><SimulatedBadge /></div>
                                <p v-else-if="realOnHold(request)" class="mt-1 text-xs text-amber-800">
                                    A real payment. Payments are simulated on this server, so approve this once real payments are back on.
                                </p>
                            </template>
                            <span v-else class="text-gray-400">--</span>
                        </AdminCell>
                        <AdminCell label="Reason"><div class="md:max-w-[240px] text-gray-600">{{ request.reason ?? '--' }}</div></AdminCell>
                        <AdminCell label="Requested" half>
                            <span class="whitespace-nowrap">{{ formatDate(request.requestedAt) }}</span>
                            <div class="text-xs text-gray-500">{{ request.createdAt }}</div>
                        </AdminCell>
                        <AdminCell actions>
                            <AdminActionButton
                                tone="primary"
                                :disabled="respondingId === request.id"
                                :aria-label="`Approve the refund for ${clientName(request)}`"
                                @click="() => askApprove(request)"
                            >Approve</AdminActionButton>
                            <AdminActionButton
                                tone="danger"
                                :disabled="respondingId === request.id"
                                :aria-label="`Reject the refund for ${clientName(request)}`"
                                @click="() => askReject(request)"
                            >Reject</AdminActionButton>
                        </AdminCell>
                    </AdminRow>
                </AdminTable>

                <Pagination :meta="refundRequests.meta" label="Refund request pages" @navigate="pendingPager.goToPage" />
            </section>

            <section aria-labelledby="failed-refunds-heading" class="space-y-4">
                <div>
                    <h2 id="failed-refunds-heading" class="text-lg font-medium text-gray-900">Failed refunds</h2>
                    <p class="mt-1 text-sm text-gray-600">
                        Approved refunds the payment provider could not complete. Nothing retries these automatically --
                        follow each one up with the client and the provider. Newest first.
                    </p>
                </div>
                <AdminFilterBar prefix="failed" prop="failedRefunds" :list="failedRefunds" dates date-label="Failed" label="Failed refund filters" />

                <AdminTable :columns="failedColumns" caption="Failed refunds" :empty="failedRefunds.data.length === 0" :empty-text="hasListFilters(failedRefunds.filters) ? 'No failed refunds match these filters.' : 'No refunds have failed.'">
                    <AdminRow v-for="refund in failedRefunds.data" :key="refund.id">
                        <AdminCell label="Client"><span class="font-medium text-gray-900">{{ clientName(refund) }}</span></AdminCell>
                        <AdminCell label="Amount" half>
                            {{ formatMoney(refund.amount, refund.currency) }}
                            <div v-if="refund.isSimulated" class="mt-1"><SimulatedBadge /></div>
                        </AdminCell>
                        <AdminCell label="Why it failed"><div class="md:max-w-[280px] text-gray-600">{{ refund.failureReason ?? '--' }}</div></AdminCell>
                        <AdminCell label="Failed" half>{{ formatDate(refund.failedAt) }}</AdminCell>
                        <AdminCell label="Reference"><span class="text-gray-500 break-all">{{ refund.reference }}</span></AdminCell>
                    </AdminRow>
                </AdminTable>
                <Pagination :meta="failedRefunds.meta" label="Failed refund pages" @navigate="failedPager.goToPage" />
            </section>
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
