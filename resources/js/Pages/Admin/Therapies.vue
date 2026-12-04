<script setup>
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import Alert from '@/Components/Alert.vue'
import Checkbox from '@/Components/Checkbox.vue'
import DangerButton from '@/Components/DangerButton.vue'
import Modal from '@/Components/Modal.vue'
import Pagination from '@/Components/Pagination.vue'
import useAlert from '@/Composables/useAlert'
import { searchPage } from '@/Composables/useAdminSearch'
import { t } from '@/Support/i18n'

defineOptions({ layout: AdminLayout })

// SCRUM-491 (the user's decision 2026-12-04): every therapy, one kind at a time, so an administrator can delete one.
// Deleting goes through the therapy's own delete route (therapies.delete / group.therapies.delete) over axios, so the
// server's rules all apply: an administrator who takes part can't have the recordings deleted "now", and a session
// under an open complaint keeps its recordings for a while -- the server's message says so.
const props = defineProps({
    therapies: { type: Object, required: true },
    type: { type: String, default: 'individual' },
    search: { type: String, default: '' },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const columns = computed(() => [
    { label: t('therapy.admin.columns.name') },
    { label: props.type === 'group' ? t('therapy.admin.columns.owner') : t('therapy.admin.columns.people') },
    { label: t('therapy.admin.columns.status') },
    { label: t('therapy.admin.columns.created') },
    { label: t('therapy.admin.columns.actions'), srOnly: true },
])

const types = [
    { value: 'individual', label: () => t('therapy.admin.types.individual') },
    { value: 'group', label: () => t('therapy.admin.types.group') },
]

function showType(type) {
    searchPage('administrator.therapies', '', { type }, false)
}

function searchFor(term) {
    searchPage('administrator.therapies', term, { type: props.type })
}

function goToPage(url) {
    if (url) router.get(url, {}, { preserveScroll: true })
}

// Security review L2: a private therapy's name isn't listed -- open it to see it (recorded as an admin read).
function displayName(therapy) {
    if (!therapy.nameHidden) return therapy.name
    return therapy.type === 'group'
        ? t('therapy.admin.private_group_name', { id: therapy.id })
        : t('therapy.admin.private_name', { id: therapy.id })
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString() : '--'
}

// The delete dialog; its "recordings now" box is unticked whenever it opens or closes.
const deleting = ref(null)
const deleteRecordingsNow = ref(false)
const busy = ref(false)
watch(deleting, () => { deleteRecordingsNow.value = false })

const offerRecordingsNow = computed(() => deleting.value?.type === 'individual' && !deleting.value?.viewerTakesPart)

async function confirmDelete() {
    const therapy = deleting.value
    const url = therapy.type === 'group'
        ? route('group.therapies.delete', { groupTherapyId: therapy.id })
        : route('therapies.delete', { therapyId: therapy.id })

    busy.value = true

    try {
        const response = await axios.delete(url, { data: offerRecordingsNow.value ? { deleteRecordingsNow: deleteRecordingsNow.value } : {} })
        deleting.value = null
        setSuccessAlertData({ message: response.data?.recordingsKeptMessage || t('therapy.admin.deleted', { name: displayName(therapy) }), time: 8000 })
        router.reload({ only: ['therapies'] })
    } catch (error) {
        setFailedAlertData({ message: error.response?.data?.message || t('therapy.admin.delete_failed') })
    } finally {
        busy.value = false
    }
}
</script>

<template>
    <Head :title="t('therapy.admin.title')" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">{{ t('therapy.admin.title') }}</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">{{ t('therapy.admin.intro') }}</p>
        </div>

        <div class="flex flex-wrap gap-2">
            <button
                v-for="option in types"
                :key="option.value"
                type="button"
                class="px-3 py-1 text-sm rounded-md border transition duration-75"
                :class="type === option.value ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                @click="() => showType(option.value)"
            >{{ option.label() }}</button>
        </div>

        <AdminSearchBox :model-value="search" :label="t('therapy.admin.search')" @search="searchFor" />

        <div class="space-y-4">
            <AdminTable :columns="columns" :caption="t('therapy.admin.title')" :empty="therapies.data.length === 0" :empty-text="t('therapy.admin.empty')">
                <AdminRow v-for="therapy in therapies.data" :key="`${therapy.type}-${therapy.id}`">
                    <AdminCell :label="t('therapy.admin.columns.name')">
                        <div class="font-medium" :class="therapy.nameHidden ? 'text-gray-600 italic' : 'text-gray-900'">{{ displayName(therapy) }}</div>
                    </AdminCell>
                    <AdminCell :label="type === 'group' ? t('therapy.admin.columns.owner') : t('therapy.admin.columns.people')">
                        <template v-if="therapy.type === 'group'">
                            <span v-if="therapy.ownerHidden" class="italic text-gray-600">{{ t('therapy.admin.anonymous') }}</span>
                            <span v-else>{{ therapy.owner ?? '--' }}</span>
                        </template>
                        <template v-else>
                            <div>
                                <span class="text-gray-500">{{ t('therapy.admin.client') }}</span>&nbsp;<span v-if="therapy.clientHidden" class="italic text-gray-600">{{ t('therapy.admin.anonymous') }}</span><span v-else>{{ therapy.client ?? '--' }}</span>
                            </div>
                            <div>
                                <span class="text-gray-500">{{ t('therapy.admin.counsellor') }}</span>&nbsp;<span>{{ therapy.counsellor ?? '--' }}</span>
                            </div>
                        </template>
                    </AdminCell>
                    <AdminCell :label="t('therapy.admin.columns.status')" half><span>{{ therapy.statusLabel }}</span></AdminCell>
                    <AdminCell :label="t('therapy.admin.columns.created')" half><span class="whitespace-nowrap">{{ formatDate(therapy.createdAt) }}</span></AdminCell>
                    <AdminCell actions>
                        <AdminActionButton :href="therapy.url" :aria-label="t('therapy.admin.open_label', { name: displayName(therapy) })">{{ t('therapy.admin.open') }}</AdminActionButton>
                        <AdminActionButton tone="danger" :aria-label="t('therapy.admin.delete_label', { name: displayName(therapy) })" @click="() => deleting = therapy">{{ t('therapy.admin.delete') }}</AdminActionButton>
                    </AdminCell>
                </AdminRow>
            </AdminTable>

            <Pagination :meta="therapies" @navigate="goToPage" />
        </div>
    </div>

    <Modal :show="!!deleting" max-width="lg" labelledby="therapy-delete-title" @close="() => deleting = null">
        <div v-if="deleting" class="p-4 sm:p-6 space-y-4">
            <h2 id="therapy-delete-title" class="text-lg font-semibold text-gray-900">{{ t('therapy.admin.confirm_title') }}</h2>
            <p class="text-sm text-gray-700">{{ t('therapy.admin.confirm', { name: displayName(deleting) }) }}</p>

            <label v-if="offerRecordingsNow" class="flex items-start gap-2 p-3 rounded-md border border-gray-200 bg-white text-sm text-gray-700">
                <Checkbox v-model:checked="deleteRecordingsNow" class="mt-0.5 shrink-0" />
                <span>
                    <span class="block font-semibold">{{ t('therapy.delete.recordings_now') }}</span>
                    <span class="block text-xs text-gray-500">{{ t('therapy.delete.recordings_now_hint') }}</span>
                </span>
            </label>
            <p v-else-if="deleting.type === 'individual' && deleting.viewerTakesPart" class="text-sm text-gray-600">{{ t('therapy.admin.takes_part') }}</p>

            <div class="flex justify-end gap-2">
                <button type="button" class="min-h-[44px] px-4 rounded-md border border-gray-300 bg-white text-sm text-gray-700 hover:bg-gray-50" @click="() => deleting = null">{{ t('therapy.admin.cancel') }}</button>
                <DangerButton :disabled="busy" @click="confirmDelete">{{ t('therapy.admin.delete') }}</DangerButton>
            </div>
        </div>
    </Modal>

    <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
</template>
