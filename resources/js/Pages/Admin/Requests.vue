<script setup>
// SCRUM-387: "Requests to resolve" -- one queue of everything waiting on an administrator
// (AdminRequestController). Each row is the personal Requests list's own badge, acting through
// requests.respond; the row itself says whether the viewer may answer it (`isRespondent`) and who
// answered it (`respondedBy`). Filters and the page are in the query string.
// SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): type, status (pending unless another, or "All",
// is picked), the day sent, and the search -- page, type, status, from, to, search in the URL.
import { computed } from 'vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import RequestBadge from '@/Components/RequestBadge.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import useAlert from '@/Composables/useAlert'
import { refreshAdminBadges } from '@/Composables/useAdminBadges'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    searchTooMany: { type: Boolean, default: false },
    requests: { type: Object, required: true },
    rows: { type: [Object, Array], default: () => ({}) },
    // Each type's label AND own page, for the rows (and their "Open ..." link). The filter's choices
    // (requests.options.type) are only value/label -- the same types, but they can't carry the page.
    types: { type: Array, required: true },
})

const { alertData, clearAlertData, setAlertData } = useAlert()
const pager = useAdminListFilters('', { only: ['requests', 'rows'] })

// Each type's label and own page (App\Support\AdminRequestQueue), by type.
const typesByValue = computed(() => Object.fromEntries(props.types.map((type) => [type.value, type])))

const includesSafeguarding = computed(() => props.types.some((type) => type.value === 'SAFEGUARDING_EXCEPTION_REQUEST'))

function rowFor(request) {
    return props.rows?.[request.id] ?? {}
}

function formatDate(value) {
    return value ? new Date(value).toLocaleString() : '--'
}

// Answered, or refused (already answered elsewhere -- SCRUM-388): reload the list and the sidebar's
// badges (the server cleared its cached counts).
function responded() {
    router.reload({ only: ['requests', 'rows'], preserveScroll: true })
    refreshAdminBadges({ force: true })
}

// SCRUM-430: a table -- the request itself (its badge, which answers it) in its own column.
const columns = [
    { label: 'Type' },
    { label: 'Sent' },
    { label: 'Request', class: 'w-[45%]' },
    { label: 'Answered' },
    { label: 'Actions', srOnly: true },
]
</script>

<template>
    <Head title="Requests to resolve" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Requests to resolve</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">
                <template v-if="includesSafeguarding">Everything waiting on an administrator: verifications, age and date-of-birth checks, refunds and safeguarding exceptions.</template>
                <template v-else>Everything waiting on an administrator: verifications, age and date-of-birth checks, and refunds.</template>
            </p>
        </div>
        <AdminFilterBar
            prop="requests"
            :also="['rows', 'searchTooMany']"
            :list="requests"
            options-as="select"
            dates
            date-label="Sent"
            search-label="Search by who sent it"
            :search-too-many="searchTooMany"
            label="Request filters"
        />

        <div class="space-y-4">
            <AdminTable :columns="columns" caption="Requests to resolve" :empty="requests.data.length === 0" :empty-text="hasListFilters(requests.filters) ? 'No requests match these filters.' : 'Nothing waiting here.'">
                <AdminRow v-for="request in requests.data" :key="request.id">
                    <AdminCell label="Type">
                        <div class="font-medium text-gray-900">{{ typesByValue[request.type]?.label ?? request.type }}</div>
                        <div class="text-xs text-gray-500">#{{ request.id }}</div>
                    </AdminCell>
                    <AdminCell label="Sent">
                        <span class="whitespace-nowrap">{{ request.createdAt ?? '--' }}</span>
                    </AdminCell>
                    <AdminCell label="Request">
                        <!-- SCRUM-587: a request involving the viewer's own care: only that it exists. -->
                        <p
                            v-if="request.involved"
                            class="px-2 py-1 rounded-md bg-gray-50 border border-gray-200 text-gray-700 text-xs"
                        >Involves you or someone in your care: another administrator handles this.</p>
                        <RequestBadge
                            v-else
                            :request="request"
                            class="!max-w-none !shadow-none !border-0 !p-0 !bg-transparent"
                            @on-data="responded"
                            @refused="responded"
                            @alert="(data) => setAlertData(data)"
                        />
                        <p
                            v-if="rowFor(request).ownAgeVerification && request.status === 'PENDING'"
                            class="mt-2 px-2 py-1 rounded-md bg-gray-50 border border-gray-200 text-gray-700 text-xs"
                        >This is your own submission, so another administrator needs to review it.</p>
                    </AdminCell>
                    <AdminCell label="Answered">
                        <template v-if="rowFor(request).respondedAt">
                            <div class="whitespace-nowrap">{{ formatDate(rowFor(request).respondedAt) }}</div>
                            <div v-if="request.respondedBy" class="text-xs text-gray-500">by {{ request.respondedBy.fullName ?? request.respondedBy.username }}</div>
                        </template>
                        <span v-else class="text-gray-500">not yet</span>
                    </AdminCell>
                    <AdminCell actions>
                        <AdminActionButton
                            v-if="typesByValue[request.type]?.page"
                            :href="route(typesByValue[request.type].page.route)"
                        >{{ typesByValue[request.type].page.label }}</AdminActionButton>
                    </AdminCell>
                </AdminRow>
            </AdminTable>

            <Pagination :meta="requests.meta" label="Request pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
