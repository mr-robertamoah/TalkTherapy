<script setup>
import { ref, watch } from 'vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import axios from 'axios'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminSimulatedSection from '@/Components/Admin/AdminSimulatedSection.vue'
import RefundRequestsTable from '@/Components/Admin/Refunds/RefundRequestsTable.vue'
import FailedRefundsTable from '@/Components/Admin/Refunds/FailedRefundsTable.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm from '@/Composables/useConfirm'
import { refreshAdminBadges } from '@/Composables/useAdminBadges'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { Head } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'
// SCRUM-525: the shared formatting (Support/format.js), English as before -- administration stays English.
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'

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
    // SCRUM-569 (SCRUM-561 M7): the same two lists for refunds of simulated payments, in their own Simulated section
    // (sim_*, sim_failed_*) -- both null when it isn't shown (payments are real here and there has never been one).
    // The lists above are about real payments only.
    simulatedRefundRequests: { type: Object, default: null },
    simulatedFailedRefunds: { type: Object, default: null },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

// SCRUM-568 (SCRUM-561 M6): a real payment's request says up front when it can't be approved while payments are
// simulated (RefundRequestsTable).
const requests = ref([...props.refundRequests.data])
const simulatedRequests = ref([...(props.simulatedRefundRequests?.data ?? [])])
const respondingId = ref(null)
// SCRUM-513: approving and rejecting are both confirmed, each with a required reason (kept on the request; a
// rejection's reason is sent to the client).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

// SCRUM-430: the shared admin tables (Components/Admin/Refunds).
function clientName(item) {
    return item.from?.fullName ?? item.from?.username ?? '--'
}

// Answered: off its list, and the sidebar's badge drops (the server cleared its cached counts).
function removeFromQueue(requestId) {
    requests.value = requests.value.filter((r) => r.id !== requestId)
    simulatedRequests.value = simulatedRequests.value.filter((r) => r.id !== requestId)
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
watch(() => props.simulatedRefundRequests, (page) => { simulatedRequests.value = [...(page?.data ?? [])] })

// SCRUM-390: the page's search, kept in the URL with the lists' filters. SCRUM-554: it changes both lists, so both
// reload and start again from their first page. `search` is page-wide: the unprefixed list takes no search of its own.
const pageFilters = useAdminListFilters('', { only: ['refundRequests', 'failedRefunds', 'simulatedRefundRequests', 'simulatedFailedRefunds', 'search'] })

// Each list's pager: only the link's page number, merged into the current URL; only that list reloads.
const pendingPager = useAdminListFilters('', { only: ['refundRequests'] })
const failedPager = useAdminListFilters('failed', { only: ['failedRefunds'] })
const simulatedPendingPager = useAdminListFilters('sim', { only: ['simulatedRefundRequests'] })
const simulatedFailedPager = useAdminListFilters('sim_failed', { only: ['simulatedFailedRefunds'] })

function searchFor(term) {
    pageFilters.apply({ search: term }, { replace: true, resetPages: ['failed', 'sim', 'sim_failed'] })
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
                    money -- that happens once the refund is actually processed. Real payments only; refunds of simulated payments
                    are in their own Simulated section below, when there are any.
                </div>
            </div>
            <AdminSearchBox :model-value="search" label="Search by the payer's name or username, or the payment reference" @search="searchFor" />

            <section aria-labelledby="pending-refunds-heading" class="space-y-4">
                <h2 id="pending-refunds-heading" class="text-lg font-medium text-gray-900">Waiting for a decision</h2>
                <AdminFilterBar prop="refundRequests" :list="refundRequests" dates date-label="Asked" label="Refund request filters" />

                <RefundRequestsTable
                    :rows="requests"
                    caption="Pending refund requests"
                    :empty-text="hasListFilters(refundRequests.filters) ? 'No pending refund requests match these filters.' : 'No refund requests are currently pending.'"
                    :responding-id="respondingId"
                    @approve="askApprove"
                    @reject="askReject"
                />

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

                <FailedRefundsTable
                    :rows="failedRefunds.data"
                    caption="Failed refunds"
                    :empty-text="hasListFilters(failedRefunds.filters) ? 'No failed refunds match these filters.' : 'No refunds have failed.'"
                />
                <Pagination :meta="failedRefunds.meta" label="Failed refund pages" @navigate="failedPager.goToPage" />
            </section>

            <!-- SCRUM-569 (SCRUM-561 M7): refunds of simulated payments, apart from the real ones above. -->
            <AdminSimulatedSection
                v-if="simulatedRefundRequests && simulatedFailedRefunds"
                id="simulated-refunds-heading"
                intro="Refund requests and refunds of payments made while payments were simulated on this server. Approving one runs every step of the refund, but no money moves and nothing is sent to Paystack. None of these are in the real lists above."
            >
                <section aria-labelledby="simulated-pending-refunds-heading" class="space-y-4">
                    <h3 id="simulated-pending-refunds-heading" class="text-base font-medium text-gray-900">Simulated: waiting for a decision</h3>
                    <AdminFilterBar prefix="sim" prop="simulatedRefundRequests" :list="simulatedRefundRequests" dates date-label="Asked" label="Simulated refund request filters" />
                    <RefundRequestsTable
                        :rows="simulatedRequests"
                        caption="Pending simulated refund requests"
                        :empty-text="hasListFilters(simulatedRefundRequests.filters) ? 'No pending simulated refund requests match these filters.' : 'No simulated refund requests are pending.'"
                        :responding-id="respondingId"
                        @approve="askApprove"
                        @reject="askReject"
                    />
                    <Pagination :meta="simulatedRefundRequests.meta" label="Simulated refund request pages" @navigate="simulatedPendingPager.goToPage" />
                </section>

                <section aria-labelledby="simulated-failed-refunds-heading" class="space-y-4">
                    <h3 id="simulated-failed-refunds-heading" class="text-base font-medium text-gray-900">Simulated: failed refunds</h3>
                    <p class="text-sm text-gray-600">Simulated refunds that could not be completed. No money was involved, so there is nothing to follow up with the provider.</p>
                    <AdminFilterBar prefix="sim_failed" prop="simulatedFailedRefunds" :list="simulatedFailedRefunds" dates date-label="Failed" label="Simulated failed refund filters" />
                    <FailedRefundsTable
                        :rows="simulatedFailedRefunds.data"
                        caption="Failed simulated refunds"
                        :empty-text="hasListFilters(simulatedFailedRefunds.filters) ? 'No failed simulated refunds match these filters.' : 'No simulated refunds have failed.'"
                    />
                    <Pagination :meta="simulatedFailedRefunds.meta" label="Simulated failed refund pages" @navigate="simulatedFailedPager.goToPage" />
                </section>
            </AdminSimulatedSection>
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
