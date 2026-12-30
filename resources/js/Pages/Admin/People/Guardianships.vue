<script setup>
// SCRUM-577 (SCRUM-573 M4): Admin > People > Guardianships -- every guardianship, newest first, 20 a page, searched by
// either person and filtered by the day it was made (AdminListFilters: page, search, from, to in the URL). A super
// administrator links a guardian to a child here ("Link guardian", AdminLinkGuardianModal).
import { computed, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminLinkGuardianModal from '@/Components/Admin/AdminLinkGuardianModal.vue'
import useAlert from '@/Composables/useAlert'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
import { ageBand } from '@/Support/ageBands'

defineOptions({ layout: AdminLayout })

defineProps({
    guardianships: { type: Object, required: true },
    inviteExpiryDays: { type: Number, default: 0 },
})

const pager = useAdminListFilters('', { only: ['guardianships'] })
const isSuperAdmin = computed(() => !!usePage().props.auth.user?.isSuperAdmin)
const linking = ref(false)
const { alertData, setSuccessAlertData, clearAlertData } = useAlert()

const columns = [
    { label: 'Guardian' },
    { label: 'Child' },
    { label: 'Since' },
    { label: 'Made by' },
]

const ageChip = (ward) => ageBand(ward.age_band)
const formatDate = (value) => (value ? new Date(value).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '')

function linked(guardianship) {
    linking.value = false
    setSuccessAlertData({ message: `${guardianship.guardian.name} is now a guardian of ${guardianship.ward.name}.` })
    router.reload({ only: ['guardianships'], preserveScroll: true })
}
</script>

<template>
    <Head title="Guardianships" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <h1 class="text-2xl font-bold text-gray-900">Guardianships</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p class="mt-2 text-sm text-gray-600">Who is a guardian of whom, newest first.</p>
            </div>
            <PrimaryButton v-if="isSuperAdmin" type="button" class="shrink-0" @click="linking = true">Link guardian</PrimaryButton>
        </div>

        <AdminFilterBar
            prop="guardianships"
            :list="guardianships"
            dates
            date-label="Made"
            search-label="Search by guardian or child's name or username"
            label="Guardianship filters"
        />

        <div>
            <AdminTable
                :columns="columns"
                caption="Guardianships"
                :empty="guardianships.data.length === 0"
                :empty-text="hasListFilters(guardianships.filters) ? 'No guardianships match these filters.' : 'No guardianships yet.'"
            >
                <AdminRow v-for="row in guardianships.data" :key="row.id">
                    <AdminCell label="Guardian">
                        <span class="block font-medium text-gray-900 break-words">{{ row.guardian.name }}</span>
                        <span v-if="row.guardian.username" class="block text-gray-500 break-all">@{{ row.guardian.username }}</span>
                    </AdminCell>
                    <AdminCell label="Child">
                        <span class="block font-medium text-gray-900 break-words">{{ row.ward.name }}</span>
                        <span v-if="row.ward.username" class="block text-gray-500 break-all">@{{ row.ward.username }}</span>
                        <AdminStatusPill class="mt-1" :label="ageChip(row.ward).label" :tone="ageChip(row.ward).tone" />
                    </AdminCell>
                    <AdminCell label="Since" half>{{ formatDate(row.created_at) }}</AdminCell>
                    <AdminCell label="Made by" half>
                        <AdminStatusPill :label="row.source === 'administration' ? 'Administration' : 'Request or link'" :tone="row.source === 'administration' ? 'indigo' : 'gray'" />
                    </AdminCell>
                </AdminRow>
            </AdminTable>

            <Pagination :meta="guardianships.meta" label="Guardianship pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <AdminLinkGuardianModal v-if="isSuperAdmin" :show="linking" :invite-days="inviteExpiryDays" @close="linking = false" @linked="linked" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
