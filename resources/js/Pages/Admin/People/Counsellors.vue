<script setup>
// SCRUM-387: the old /administrator "counsellors > show" tab as its own page -- the admin.counsellors
// list with "get more" paging and a name search (SCRUM-390: the shared admin search). The search is
// in the URL (?search=), so a search can be shared or reloaded.
import { Head } from '@inertiajs/vue3'
import { onMounted, ref, watch } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import FormLoader from '@/Components/FormLoader.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CounsellorModal from '@/Components/CounsellorModal.vue'
import Alert from '@/Components/Alert.vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminCounsellorRow from '@/Components/Admin/AdminCounsellorRow.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm from '@/Composables/useConfirm'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    search: { type: String, default: '' },
})

// SCRUM-390: the shared admin search (AdminSearchBox, ?search= on admin.counsellors).
const term = ref(props.search)
const counsellors = ref([])
const nextPage = ref(1)
const loading = ref(false)
let latest = 0

async function getCounsellors({ reset = false } = {}) {
    if (reset) nextPage.value = 1
    if (!nextPage.value) return

    const ticket = ++latest
    const page = nextPage.value
    const query = { page }
    if (term.value) query.search = term.value

    loading.value = true
    await axios.get(route('admin.counsellors', query))
        .then((res) => {
            if (ticket !== latest) return
            counsellors.value = page > 1 ? [...counsellors.value, ...res.data.data] : [...res.data.data]
            nextPage.value = res.data?.links?.next ? page + 1 : 0
        })
        .catch((err) => console.error(err))
        .finally(() => {
            if (ticket === latest) loading.value = false
        })
}

// Keep the URL in step without a server round trip (the list is fetched over the API): the
// history entry Inertia saved stays, with its URL and its `search` prop changed, so coming back to
// it (back/forward, a restored tab) shows this search, not the one the page was first opened with.
function searchFor(search) {
    term.value = search
    const url = route('administrator.counsellors', search ? { search } : {})
    const state = window.history.state ?? {}
    window.history.replaceState({ ...state, url, props: { ...(state.props ?? {}), search } }, '', url)
    getCounsellors({ reset: true })
}

// And the other way: a visit that brings a different ?search= shows it.
watch(() => props.search, (search) => {
    if ((search ?? '') !== term.value) {
        term.value = search ?? ''
        getCounsellors({ reset: true })
    }
})

onMounted(() => getCounsellors({ reset: true }))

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
        counsellors.value = counsellors.value.filter((c) => c.id !== counsellor.id)
    })
}
</script>

<template>
    <Head title="Counsellors" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Counsellors</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">Every counsellor profile. A super administrator can remove one that has nothing in progress.</p>
        </div>

        <AdminSearchBox :model-value="term" label="Search by name or username" @search="searchFor" />

        <div class="relative">
            <FormLoader class="mx-auto" :show="loading" :text="'getting counsellors'" />

            <AdminTable
                :columns="columns"
                caption="Counsellors"
                :empty="!loading && counsellors.length === 0"
                empty-text="No counsellors found."
            >
                <AdminCounsellorRow
                    v-for="counsellor in counsellors"
                    :key="counsellor.id"
                    :counsellor="counsellor"
                    @view="(c) => { viewing = c; lastViewed = c }"
                    @delete="askDelete"
                />
            </AdminTable>

            <div v-if="nextPage && counsellors.length && !loading" class="flex justify-center pt-6">
                <PrimaryButton @click="() => getCounsellors()">get more</PrimaryButton>
            </div>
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
