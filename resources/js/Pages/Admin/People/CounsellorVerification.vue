<script setup>
import { failureMessage } from '@/Support/confirm'
// SCRUM-387: the old /administrator "counsellors > verification requests" tab as its own page --
// counsellors' verification requests. Each opens the licence review modal, answered through requests.respond. The
// same requests are in "Requests to resolve" too.
// SCRUM-31: the renewals -- verifications ending soon, ended or revoked, each with its history and (while current) a
// revoke action.
// SCRUM-555: two tabs (`view`: requests, the default, or renewals), each a list of 20 paged and filtered in the URL
// (AdminListFilters): the requests by status (pending unless another, or "All", is picked) and the day sent (page,
// status, from, to); the renewals by ending soon or ended (renewals_page, renewals_state). The search above applies to
// whichever is shown. Only the shown tab's list is sent (the other is null).
import { Head, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Alert from '@/Components/Alert.vue'
import Modal from '@/Components/Modal.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminTabs from '@/Components/Admin/AdminTabs.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminVerificationRequestRow from '@/Components/Admin/AdminVerificationRequestRow.vue'
import AdminRenewalRow from '@/Components/Admin/AdminRenewalRow.vue'
import CounsellorVerificationPanel from '@/Components/Admin/CounsellorVerificationPanel.vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import useAlert from '@/Composables/useAlert'
import useAdminListFilters, { useAdminTabs } from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import { refreshAdminBadges } from '@/Composables/useAdminBadges'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    view: { type: String, default: 'requests' },
    requests: { type: Object, default: null },
    renewals: { type: Object, default: null },
    renewalWindowDays: { type: Number, default: 30 },
    search: { type: String, default: '' },
})

const { alertData, clearAlertData, setAlertData, setFailedAlertData } = useAlert()

// The tabs, in the URL as `view` (left out for the requests).
const tabs = [
    { key: 'requests', label: 'Verification requests' },
    { key: 'renewals', label: 'Renewals' },
]
const selectedTab = ref(props.view)
watch(() => props.view, (view) => { selectedTab.value = view })
const tabLoading = computed(() => selectedTab.value !== props.view)
const pageTabs = useAdminTabs('requests', { requests: ['requests'], renewals: ['renewals'] }, { param: 'view', always: ['view'] })

function selectTab(key) {
    selectedTab.value = key
    pageTabs.select(key)
}

// SCRUM-390: the page's search, kept in the URL; a new one sends both lists back to their first page.
const pageSearch = useAdminListFilters('', { only: ['requests', 'renewals', 'search'] })
const requestPager = useAdminListFilters('', { only: ['requests'] })
const renewalPager = useAdminListFilters('renewals', { only: ['renewals'] })

function searchFor(term) {
    pageSearch.apply({ search: term }, { replace: true, resetPages: ['renewals'] })
}

// This page of requests; an answer replaces its row here.
const rows = ref([...(props.requests?.data ?? [])])
watch(() => props.requests, (requests) => { rows.value = [...(requests?.data ?? [])] })

function reloadRequests() {
    router.reload({ only: ['requests'], preserveScroll: true })
}

// SCRUM-526: a rejection carries the administrator's reason (required; the counsellor is told it). Resolves with
// nothing on success, or the failure's message -- the reject dialog keeps it (and the typed reason) on screen.
function respond(requestId, response, reason = null) {
    return axios.post(route('requests.respond', { requestId }), { response: response.toUpperCase(), ...(reason ? { reason } : {}) })
        .then((res) => {
            if (res.data.error) {
                setFailedAlertData({ message: res.data.error })
                return res.data.error
            }

            const index = rows.value.findIndex((request) => request.id == res.data.request.id)
            if (index !== -1) rows.value.splice(index, 1, res.data.request)
            // The sidebar's badge (the server cleared its cached counts).
            refreshAdminBadges({ force: true })
        })
        .catch((err) => {
            const message = failureMessage(err, 'Something unfortunate happened. Please try again later.')
            setFailedAlertData({ message })

            // SCRUM-388: refused (e.g. answered in another tab) -- show what's true now.
            if (err.response?.status == 422) {
                reloadRequests()
                refreshAdminBadges({ force: true })
            }

            return message
        })
}

// SCRUM-430: both lists are tables; a renewal's history and revoke open in a dialog.
const requestColumns = [
    { label: 'Counsellor' },
    { label: 'Status' },
    { label: 'Sent' },
    { label: 'Actions', srOnly: true },
]
const renewalColumns = [
    { label: 'Counsellor' },
    { label: 'Verification' },
    { label: 'Re-verification' },
    { label: 'Actions', srOnly: true },
]
const openRenewalId = ref(null)
const openRenewal = computed(() => props.renewals?.data.find((c) => c.id === openRenewalId.value) ?? null)

function revoked(verification) {
    if (openRenewal.value) openRenewal.value.verification = verification
}

const renewalsEnded = computed(() => props.renewals?.filters?.state === 'ended')
</script>

<template>
    <Head title="Counsellor verification" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Counsellor verification</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p v-if="view === 'renewals'" class="mt-2 text-sm text-gray-600">Verifications ending in the next {{ renewalWindowDays }} days, or ones that have ended or were revoked. Counsellors are reminded to re-verify; their requests appear under the request filters.</p>
            <p v-else class="mt-2 text-sm text-gray-600">Counsellors asking to be verified. Open one to see their licences, then accept or reject it.</p>
        </div>

        <AdminSearchBox :model-value="search" label="Search by the counsellor's name or username" @search="searchFor" />

        <AdminTabs :tabs="tabs" :active="selectedTab" label="Counsellor verification sections" @change="selectTab">
            <p v-if="tabLoading" class="text-sm text-gray-600" role="status">Loading…</p>

            <div v-if="selectedTab === 'renewals' && renewals" class="space-y-4">
                <AdminFilterBar prefix="renewals" prop="renewals" :list="renewals" :option-labels="{ state: 'Show' }" label="Renewal filters" />

                <AdminTable
                    :columns="renewalColumns"
                    caption="Verification renewals"
                    :empty="renewals.data.length === 0"
                    :empty-text="search ? 'No renewals match this search.' : (renewalsEnded ? 'No verifications have ended or been revoked.' : `No verifications end in the next ${renewalWindowDays} days.`)"
                >
                    <AdminRenewalRow
                        v-for="counsellor in renewals.data"
                        :key="counsellor.id"
                        :counsellor="counsellor"
                        @open="(c) => openRenewalId = c.id"
                    />
                </AdminTable>

                <Pagination :meta="renewals.meta" label="Renewal pages" @navigate="renewalPager.goToPage" />
            </div>

            <div v-else-if="selectedTab === 'requests' && requests" class="space-y-4">
                <AdminFilterBar prop="requests" :list="requests" dates date-label="Sent" label="Verification request filters" />

                <AdminTable
                    :columns="requestColumns"
                    caption="Counsellor verification requests"
                    :empty="rows.length === 0"
                    :empty-text="search || hasListFilters(requests.filters) ? 'No verification requests match these filters.' : 'No verification requests are waiting.'"
                >
                    <AdminVerificationRequestRow
                        v-for="request in rows"
                        :key="request.id"
                        :request="request"
                        :respond-with="(response, reason) => respond(request.id, response, reason)"
                    />
                </AdminTable>

                <Pagination :meta="requests.meta" label="Verification request pages" @navigate="requestPager.goToPage" />
            </div>
        </AdminTabs>
    </div>

    <Modal :show="!!openRenewal" :title="openRenewal ? `${openRenewal.name}'s verification` : ''" size="lg" @close="() => openRenewalId = null">
        <div v-if="openRenewal" class="p-4 sm:p-6 space-y-3">
            <CounsellorVerificationPanel
                :counsellor-id="openRenewal.id"
                :verification="openRenewal.verification"
                @revoked="revoked"
                @alert="(data) => setAlertData({ time: 5000, ...data })"
            />
            <div class="flex justify-end">
                <button type="button" class="min-h-[44px] px-4 rounded-md border border-gray-300 bg-white text-sm text-gray-700 hover:bg-gray-50" @click="() => openRenewalId = null">Close</button>
            </div>
        </div>
    </Modal>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
