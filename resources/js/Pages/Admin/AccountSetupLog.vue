<script setup>
// SCRUM-578 (SCRUM-573 M5): the account-setup log -- every account a super administrator created, counsellor they made
// or verified, guardian they linked and invite they sent again, newest first. Super administrators only (the server
// answers 403 to anyone else). 20 a page with the shared filter bar (AdminListFilters): the action, the day and a
// search over the administrator's, the person's and the related person's names and usernames -- page, action, from,
// to, search in the URL. Rows can't be changed or deleted. A long reason is cut short until "Show all" is pressed.
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
// Dates in UTC, the days the date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

defineOptions({ layout: AdminLayout })

defineProps({
    events: { type: Object, required: true },
})

const list = useAdminListFilters('', { only: ['events'] })

const columns = [
    { label: 'When' },
    { label: 'What' },
    { label: 'Administrator' },
    { label: 'Person' },
    { label: 'Reason' },
]

// A reason longer than this is cut short until it is opened.
const SHORT = 140
const opened = ref(new Set())
const isLong = (reason) => (reason ?? '').length > SHORT
const shown = (event) => (isLong(event.reason) && !opened.value.has(event.id) ? `${event.reason.slice(0, SHORT).trimEnd()}…` : event.reason)

function toggle(id) {
    const next = new Set(opened.value)
    next.has(id) ? next.delete(id) : next.add(id)
    opened.value = next
}

const formatDate = (value) => formatUtc(value) || '--'
</script>

<template>
    <Head title="Account setup log" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Account setup log</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">
                Every account a super administrator created, counsellor they made or verified, guardian they linked and
                invite they sent again, with the reason they gave. Entries are kept permanently and can't be changed.
            </p>
        </div>

        <AdminFilterBar
            prop="events"
            :list="events"
            options-as="select"
            :option-labels="{ action: 'Show' }"
            dates
            date-label="Done"
            search-label="Search by administrator or person's name or username"
            label="Account setup log filters"
        />

        <div>
            <AdminTable
                :columns="columns"
                caption="Account setup log"
                :empty="events.data.length === 0"
                :empty-text="hasListFilters(events.filters) ? 'Nothing recorded matches these filters.' : 'Nothing recorded yet.'"
            >
                <AdminRow v-for="event in events.data" :key="event.id">
                    <AdminCell label="When" half><span class="whitespace-nowrap">{{ formatDate(event.at) }}</span></AdminCell>
                    <AdminCell label="What" half>
                        <AdminStatusPill :label="event.actionLabel" :tone="event.tone" />
                    </AdminCell>
                    <AdminCell label="Administrator">
                        <span class="block font-medium text-gray-900 break-words">{{ event.admin.name }}</span>
                        <span v-if="event.admin.username" class="block text-gray-500 break-all">@{{ event.admin.username }}</span>
                    </AdminCell>
                    <AdminCell label="Person">
                        <span class="block font-medium text-gray-900 break-words">{{ event.subject.name }}</span>
                        <span v-if="event.subject.username" class="block text-gray-500 break-all">@{{ event.subject.username }}</span>
                        <span v-if="event.related" class="mt-1 block text-gray-700 break-words">
                            <span class="text-gray-500">{{ event.relatedLabel ?? 'With' }}:</span>
                            {{ event.related.name }}
                        </span>
                        <span v-if="event.related?.username" class="block text-gray-500 break-all">@{{ event.related.username }}</span>
                        <span v-if="event.dob" class="mt-1 block text-gray-700">
                            <span class="text-gray-500">Date of birth:</span>
                            {{ event.dob.old ?? 'none' }} &rarr; {{ event.dob.new ?? 'none' }}
                        </span>
                    </AdminCell>
                    <AdminCell label="Reason">
                        <template v-if="event.reason">
                            <p class="whitespace-pre-line break-words text-gray-800">{{ shown(event) }}</p>
                            <button
                                v-if="isLong(event.reason)"
                                type="button"
                                class="mt-1 text-sm text-gray-700 underline hover:text-gray-900"
                                :aria-expanded="opened.has(event.id)"
                                @click="() => toggle(event.id)"
                            >{{ opened.has(event.id) ? 'Show less' : 'Show all' }}</button>
                        </template>
                        <span v-else class="text-gray-500">--</span>
                    </AdminCell>
                </AdminRow>
            </AdminTable>

            <Pagination :meta="events.meta" label="Account setup log pages" @navigate="list.goToPage" />
        </div>
    </div>
</template>
