<script setup>
// SCRUM-387: the old /administrator "counsellors > show" tab as its own page. SCRUM-555: paged and filtered on the page
// itself -- 20 a page, the page, search and filters in the URL (page, search, verification, suspended, organisation;
// AdminListFilters), no longer "get more" over the admin.counsellors API.
import { Head, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CounsellorModal from '@/Components/CounsellorModal.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminCounsellorRow from '@/Components/Admin/AdminCounsellorRow.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm from '@/Composables/useConfirm'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'

defineOptions({ layout: AdminLayout })

defineProps({
    counsellors: { type: Object, required: true },
})

const pager = useAdminListFilters('', { only: ['counsellors'] })
const optionLabels = { verification: 'Verification', suspended: 'Suspension', organisation: 'Organisation' }

// SCRUM-430: a table; the delete confirmation is the page's (one for the list).
const columns = [
    { label: 'Counsellor' },
    { label: 'Profession' },
    { label: 'Contact' },
    { label: 'Verification' },
    { label: 'Actions', srOnly: true },
]

const { alertData, setSuccessAlertData, clearAlertData } = useAlert()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()
const viewing = ref(null)
const lastViewed = ref(null)

// SCRUM-538: asks first; a refusal (e.g. they still have a pending session) keeps the dialog open with the reason.
function askDelete(counsellor) {
    ask({
        title: `Delete ${counsellor.name}'s counsellor profile?`,
        message: "Their counsellor profile is closed for good and their former clients are told; you can't undo this.",
        confirmLabel: 'delete counsellor profile',
    }, async () => {
        await axios.delete(route('admin.counsellors.delete', { counsellorId: counsellor.id }))
        setSuccessAlertData({ message: `${counsellor.name}'s counsellor account has been deleted.` })
        // This page again, so it fills up from the next one.
        router.reload({ only: ['counsellors'], preserveScroll: true })
    })
}
</script>

<template>
    <Head title="Counsellors" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Counsellors</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">Every counsellor profile, newest first. A super administrator can remove one that has nothing in progress.</p>
        </div>

        <AdminFilterBar
            prop="counsellors"
            :list="counsellors"
            options-as="select"
            :option-labels="optionLabels"
            search-label="Search by name or username"
            label="Counsellor filters"
        />

        <div>
            <AdminTable
                :columns="columns"
                caption="Counsellors"
                :empty="counsellors.data.length === 0"
                :empty-text="hasListFilters(counsellors.filters) ? 'No counsellors match these filters.' : 'No counsellors found.'"
            >
                <AdminCounsellorRow
                    v-for="counsellor in counsellors.data"
                    :key="counsellor.id"
                    :counsellor="counsellor"
                    @view="(c) => { viewing = c; lastViewed = c }"
                    @delete="askDelete"
                />
            </AdminTable>

            <Pagination :meta="counsellors.meta" label="Counsellor pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <!-- Kept mounted once opened (the last one shown), so it opens and closes like any modal. -->
    <CounsellorModal v-if="lastViewed" :show="!!viewing" :counsellor="lastViewed" @close="() => viewing = null" />

    <!-- SCRUM-538: deleting a counsellor profile, on the shared confirmation. -->
    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel">
        <p class="mt-2 text-sm text-gray-600">
            This is the same eligibility-gated deletion the counsellor themselves would trigger -- it fails if they have
            pending sessions, an in-session therapy, an active group therapy or organisation affiliation, or pending
            requests awaiting their decision.
        </p>
    </ConfirmDialog>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
