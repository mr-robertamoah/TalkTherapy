<script setup>
// SCRUM-387: the old /administrator "others > howTos" tab as its own page.
// SCRUM-527: like the other admin lists -- server-paged (?page=), searched by name or page (?search=), a table
// (AdminTable / AdminHowToRow) with each how-to's actions in its row. SCRUM-555: 20 a page, the shared filter bar.
import { Head, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminHowToRow from '@/Components/Admin/AdminHowToRow.vue'
import AdminHowToCreateModal from '@/Components/AdminHowToCreateModal.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import useAlert from '@/Composables/useAlert'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'

defineOptions({ layout: AdminLayout })

defineProps({
    howTos: { type: Object, required: true },
})

const pager = useAdminListFilters('', { only: ['howTos'] })

const { alertData, clearAlertData, setSuccessAlertData } = useAlert()

const creating = ref(false)

const columns = [
    { label: 'How-to' },
    { label: 'Page' },
    { label: 'Steps' },
    { label: 'Created' },
    { label: 'Actions', srOnly: true },
]

// After a create, edit or delete: what's listed now.
function changed(message) {
    if (message) setSuccessAlertData({ message })
    router.reload({ only: ['howTos'] })
}

function created() {
    creating.value = false
    changed('The how-to has been created.')
}
</script>

<template>
    <Head title="How-tos" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">How-tos</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">The guided tours shown on the app's pages. Create, edit or remove them here.</p>
        </div>

        <div class="flex flex-wrap items-end justify-between gap-4">
            <AdminFilterBar class="grow" prop="howTos" :list="howTos" search-label="Search by name or page" label="How-to filters" />
            <PrimaryButton @click="creating = true">create how-to</PrimaryButton>
        </div>

        <div class="space-y-4">
            <AdminTable :columns="columns" caption="How-tos" :empty="howTos.data.length === 0" :empty-text="hasListFilters(howTos.filters) ? 'No how-tos match.' : 'No how-tos yet.'">
                <AdminHowToRow v-for="howTo in howTos.data" :key="howTo.id" :how-to="howTo" @changed="changed" />
            </AdminTable>

            <Pagination :meta="howTos.meta" label="How-to pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <AdminHowToCreateModal :show="creating" @created="created" @close="creating = false" />

    <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
</template>
