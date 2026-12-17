<script setup>
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import SuspensionCard from '@/Components/SuspensionCard.vue'
import Modal from '@/Components/Modal.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminSuspensionRow from '@/Components/Admin/AdminSuspensionRow.vue'
import useAlert from '@/Composables/useAlert'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-359: every suspension, appeals waiting first, then those in force. Suspensions are applied
// from a report's page; lifting one and deciding an appeal need a super administrator.
// SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): state (in force, lifted, appeal waiting), scope,
// the day applied, and the search -- page, state, scope, from, to, search in the URL.

const props = defineProps({
    searchTooMany: { type: Boolean, default: false },
    suspensions: { type: Object, required: true },
    canManage: { type: Boolean, default: false },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const pager = useAdminListFilters('', { only: ['suspensions'] })

// SCRUM-430: a table; a row's details and actions open in a dialog holding the suspension's card,
// looked up by id so it shows the page's fresh copy after an action reloads it.
const columns = [
    { label: 'Person' },
    { label: 'Scope' },
    { label: 'Status' },
    { label: 'Period' },
    { label: 'Applied by' },
    { label: 'Actions', srOnly: true },
]
const openId = ref(null)
const opened = computed(() => props.suspensions.data.find((s) => s.id === openId.value) ?? null)

function done(message) {
    openId.value = null
    setSuccessAlertData({ message })
}
</script>

<template>
    <Head title="Suspensions" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Suspensions</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    People suspended after a report. Appeals waiting for a decision are listed first.
                    <template v-if="!canManage"> Only a super administrator can lift a suspension or decide an appeal.</template>
                </div>
            </div>
            <AdminFilterBar
                prop="suspensions"
                :also="['searchTooMany']"
                :list="suspensions"
                :option-labels="{ state: 'State', scope: 'Scope' }"
                dates
                date-label="Applied"
                search-label="Search by the suspended person's name or username"
                :search-too-many="searchTooMany"
                label="Suspension filters"
            />

            <div class="space-y-4">
                <AdminTable :columns="columns" caption="Suspensions" :empty="suspensions.data.length === 0" :empty-text="hasListFilters(suspensions.filters) ? 'No suspensions match these filters.' : 'No suspensions.'">
                    <AdminSuspensionRow
                        v-for="suspension in suspensions.data"
                        :key="suspension.id"
                        :suspension="suspension"
                        @open="(s) => openId = s.id"
                    />
                </AdminTable>
                <Pagination :meta="suspensions.meta" label="Suspension pages" @navigate="pager.goToPage" />
            </div>
        </div>
    </div>

    <Modal :show="!!opened" size="lg" title="Suspension" @close="() => openId = null">
        <div v-if="opened" class="p-4 sm:p-6 space-y-3">
            <SuspensionCard
                :suspension="opened"
                @done="done"
                @failed="(message) => setFailedAlertData({ message })"
            />
            <div class="flex justify-end">
                <button type="button" class="min-h-[44px] px-4 rounded-md border border-gray-300 bg-white text-sm text-gray-700 hover:bg-gray-50" @click="() => openId = null">Close</button>
            </div>
        </div>
    </Modal>

    <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
</template>
