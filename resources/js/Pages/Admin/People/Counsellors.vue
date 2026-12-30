<script setup>
// SCRUM-387: the old /administrator "counsellors > show" tab as its own page. SCRUM-555: paged and filtered on the page
// itself -- 20 a page, the page, search and filters in the URL (page, search, verification, suspended, organisation;
// AdminListFilters), no longer "get more" over the admin.counsellors API.
// SCRUM-576 (SCRUM-573 M3): a super administrator can add a verified counsellor ("Add counsellor": someone with an
// account, or a new person) and verify one who isn't verified ("Verify now"), each with a reason only administrators see.
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CounsellorModal from '@/Components/CounsellorModal.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminCounsellorRow from '@/Components/Admin/AdminCounsellorRow.vue'
import AdminAddCounsellorModal from '@/Components/Admin/AdminAddCounsellorModal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm from '@/Composables/useConfirm'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    counsellors: { type: Object, required: true },
    // SCRUM-576: the "Add counsellor" form's choices (super administrators only; empty otherwise).
    professions: { type: Array, default: () => [] },
    inviteExpiryDays: { type: Number, default: 0 },
    // { min, max }: the reason's length for "Add counsellor" and "Verify now".
    reasonLimits: { type: Object, default: () => ({ min: 10, max: 1000 }) },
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

// SCRUM-576: "Add counsellor" and "Verify now" (super administrators). After an addition the list goes back to its
// first page, filters kept (newest first, so the new counsellor leads it unless filtered out); a verification reloads
// the page it is on.
const isSuperAdmin = computed(() => !!usePage().props.auth.user?.isSuperAdmin)
const adding = ref(false)

function added(counsellor) {
    adding.value = false
    setSuccessAlertData({ message: `${counsellor.name} is now a verified counsellor.` })
    // A URL with no page: page 1 (pageQuery()).
    pager.goToPage(window.location.pathname)
}

// User decision A (2026-12-30): lifting a revocation shows the latest one (when, by whom, why) and needs its own tick.
const verifying = ref(null)
const liftRevocation = ref(false)

function askVerify(counsellor) {
    const revoked = counsellor.verification?.state === 'revoked'
    verifying.value = counsellor
    liftRevocation.value = false

    ask({
        title: revoked ? `Lift the revocation and verify ${counsellor.name}?` : `Verify ${counsellor.name} now?`,
        message: 'They become a verified counsellor straight away, for the usual verification period, without documents. A verification request of theirs that is still waiting is closed. They are told; your reason is not shown to them.',
        confirmLabel: revoked ? 'Lift and verify' : 'Verify now',
        variant: revoked ? 'warning' : 'primary',
        reason: 'required',
        reasonLabel: `Reason, at least ${props.reasonLimits.min} characters (only administrators see this)`,
        reasonMax: props.reasonLimits.max,
    }, async (reason) => {
        if (revoked && !liftRevocation.value) return 'Tick that you have read why it was revoked and want to lift it.'
        if ((reason ?? '').length < props.reasonLimits.min) return `Give a reason of at least ${props.reasonLimits.min} characters.`

        await axios.post(route('admin.account_setup.counsellors.verify', { counsellorId: counsellor.id }), { reason, ...(revoked ? { liftRevocation: true } : {}) })
        setSuccessAlertData({ message: `${counsellor.name} is now verified.` })
        router.reload({ only: ['counsellors'], preserveScroll: true })
    })
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium' }) : 'an unknown date'
}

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
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <h1 class="text-2xl font-bold text-gray-900">Counsellors</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p class="mt-2 text-sm text-gray-600">Every counsellor profile, newest first. A super administrator can add and verify counsellors, and remove one that has nothing in progress.</p>
            </div>
            <PrimaryButton v-if="isSuperAdmin" type="button" class="shrink-0" @click="adding = true">Add counsellor</PrimaryButton>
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
                    @verify="askVerify"
                />
            </AdminTable>

            <Pagination :meta="counsellors.meta" label="Counsellor pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <!-- Kept mounted once opened (the last one shown), so it opens and closes like any modal. -->
    <CounsellorModal v-if="lastViewed" :show="!!viewing" :counsellor="lastViewed" @close="() => viewing = null" />

    <AdminAddCounsellorModal
        v-if="isSuperAdmin"
        :show="adding"
        :professions="professions"
        :invite-days="inviteExpiryDays"
        :reason-limits="reasonLimits"
        @close="adding = false"
        @created="added"
    />

    <!-- SCRUM-538: deleting a counsellor profile, on the shared confirmation (SCRUM-576: and verifying one now). -->
    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel">
        <div v-if="confirmDialog.variant === 'warning' && verifying" class="mt-3 space-y-3">
            <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                <p class="font-semibold">Revoked {{ formatDate(verifying.revocation?.at ?? verifying.verification?.revokedAt) }}<template v-if="verifying.revocation?.by"> by {{ verifying.revocation.by.name }}<template v-if="verifying.revocation.by.username"> (@{{ verifying.revocation.by.username }})</template></template></p>
                <p class="mt-1 whitespace-pre-line break-words">{{ verifying.revocation?.reason || 'No reason was recorded.' }}</p>
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-800">
                <input v-model="liftRevocation" type="checkbox" class="mt-0.5 rounded border-gray-300 text-gray-800 focus:ring-indigo-500" :disabled="confirmDialog.busy" />
                <span>I've read why this was revoked and want to lift it.</span>
            </label>
        </div>
        <p v-if="confirmDialog.variant === 'danger'" class="mt-2 text-sm text-gray-600">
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
