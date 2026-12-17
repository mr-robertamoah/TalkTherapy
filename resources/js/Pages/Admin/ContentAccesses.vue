<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
// SCRUM-554: dates in UTC, the days the date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-360: every time an administrator read content they could only reach as an administrator
// (a private therapy's or discussion's messages and files, a licence or identity document).
// Super administrators only. Rows can't be changed or deleted.
// SCRUM-555: 20 a page with the shared filter bar (AdminListFilters): what was read (`resource`), the day, and the
// search -- page, resource, from, to, search in the URL. One administrator (`admin`) or one thing read (`subject`,
// `subject_id`) are the page's own filters, picked from a row.

const props = defineProps({
    accesses: { type: Object, required: true },
    filters: { type: Object, required: true },
})

const list = useAdminListFilters('', { only: ['accesses', 'filters'] })

// One of the page's own filters (they keep the list's; the list goes back to its first page).
function filter(changes) {
    list.apply(changes)
}

// SCRUM-430: the shared admin table.
const columns = [
    { label: 'When' },
    { label: 'Administrator' },
    { label: 'Read' },
    { label: 'Of' },
    { label: 'From' },
]

const formatDate = (value) => formatUtc(value) || '--'
</script>

<template>
    <Head title="Read log" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Admin read log</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    Every time an administrator opened a conversation, file or document they could only reach because
                    they are an administrator. Entries are kept permanently and can't be changed. Confidential messages
                    read during a complaint review are recorded on the report itself.
                </div>
            </div>
            <AdminFilterBar
                prop="accesses"
                :list="accesses"
                options-as="select"
                :option-labels="{ resource: 'Show' }"
                dates
                date-label="Read"
                search-label="Search by the administrator's name or username"
                label="Read log filters"
            />

            <div v-if="filters.admin || filters.subject" class="flex flex-wrap items-center gap-3">
                <button
                    v-if="filters.admin"
                    type="button"
                    class="text-sm text-gray-700 underline hover:text-gray-900"
                    @click="() => filter({ admin: null })"
                >show every administrator</button>
                <button
                    v-if="filters.subject"
                    type="button"
                    class="text-sm text-gray-700 underline hover:text-gray-900"
                    @click="() => filter({ subject: null, subject_id: null })"
                >show everything read, not just {{ filters.subjectLabel ?? `this ${filters.subject}` }}</button>
            </div>

            <div class="space-y-4">
                <AdminTable :columns="columns" caption="Admin read log" :empty="accesses.data.length === 0" :empty-text="hasListFilters(accesses.filters) || filters.admin || filters.subject ? 'Nothing recorded matches these filters.' : 'Nothing recorded.'">
                    <AdminRow v-for="access in accesses.data" :key="access.id">
                        <AdminCell label="When" half><span class="whitespace-nowrap">{{ formatDate(access.at) }}</span></AdminCell>
                        <AdminCell label="Administrator">
                            <button
                                type="button"
                                class="underline text-gray-800 hover:text-gray-900 text-left"
                                :aria-label="`Show only what ${access.admin.name} read`"
                                @click="() => filter({ admin: access.admin.id })"
                            >{{ access.admin.name }}</button>
                        </AdminCell>
                        <AdminCell label="Read">
                            {{ access.resourceLabel ?? access.resource }}
                            <span v-if="access.page && access.page > 1" class="text-gray-500">(page {{ access.page }})</span>
                        </AdminCell>
                        <AdminCell label="Of">
                            <button
                                v-if="access.subjectKey"
                                type="button"
                                class="underline text-gray-800 hover:text-gray-900 text-left"
                                :aria-label="`Show only what was read of ${access.subject}`"
                                @click="() => filter({ subject: access.subjectKey, subject_id: access.subjectId })"
                            >{{ access.subject }}</button>
                            <template v-else>{{ access.subject }}</template>
                            <span v-if="access.fileId" class="text-gray-500">· {{ access.fileName ?? 'an attachment' }}</span>
                        </AdminCell>
                        <AdminCell label="From" half><span class="text-gray-500">{{ access.ip ?? '--' }}</span></AdminCell>
                    </AdminRow>
                </AdminTable>

                <Pagination :meta="accesses.meta" label="Read log pages" @navigate="list.goToPage" />
            </div>
        </div>
    </div>
</template>
