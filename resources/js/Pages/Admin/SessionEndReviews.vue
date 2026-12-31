<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
// SCRUM-554: dates in UTC, the days the date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-558 (M5): "Sessions awaiting a decision" -- sessions whose end an administrator has to decide (a concern was
// raised, or the platform couldn't confirm it by itself). 20 a page with the shared filter bar (status, reason, the day
// it was opened, the reference). A row never shows who is in the session or what was written: opening it does, and is
// recorded. Sessions the viewer is involved in aren't listed at all.

defineProps({
    reviews: { type: Object, required: true },
})

const pager = useAdminListFilters('', { only: ['reviews'] })

const columns = [
    { label: 'Reference' },
    { label: 'Why' },
    { label: 'Therapy' },
    { label: 'Opened' },
    { label: 'Status' },
    { label: 'Actions', srOnly: true },
]

const formatDate = (value) => formatUtc(value) || '--'
// superseded: the session stopped waiting for its end some other way, or was deleted (closed undecided).
const statusLabel = (review) => ({ open: 'waiting', superseded: 'closed undecided' })[review.status]
    ?? (review.decision === 'held' ? 'decided: held' : 'decided: abandoned')
const statusTone = (review) => ({ open: 'amber', superseded: 'gray' })[review.status] ?? 'green'
</script>

<template>
    <Head title="Sessions awaiting a decision" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Sessions awaiting a decision</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    Sessions whose end an administrator has to decide: someone raised a concern, or TalkTherapy couldn't
                    confirm it by itself. Sessions you are involved in are left out -- another administrator decides those.
                </div>
            </div>
            <AdminFilterBar
                prop="reviews"
                :list="reviews"
                dates
                date-label="Opened"
                search-label="Search by reference"
                label="Session review filters"
            />

            <div class="space-y-4">
                <AdminTable :columns="columns" caption="Sessions awaiting a decision" :empty="reviews.data.length === 0" :empty-text="hasListFilters(reviews.filters) ? 'No reviews match these filters.' : 'Nothing waiting here.'">
                    <AdminRow v-for="review in reviews.data" :key="review.id">
                        <AdminCell label="Reference" half><span class="whitespace-nowrap font-medium text-gray-900">{{ review.reference }}</span></AdminCell>
                        <AdminCell label="Why"><span class="text-gray-700">{{ review.reasonLabel }}</span></AdminCell>
                        <AdminCell label="Therapy" half><span class="text-gray-700">{{ review.kind === 'group' ? 'Group' : 'One-to-one' }}</span></AdminCell>
                        <AdminCell label="Opened" half><span class="whitespace-nowrap">{{ formatDate(review.createdAt) }}</span></AdminCell>
                        <AdminCell label="Status" half>
                            <AdminStatusPill :label="statusLabel(review)" :tone="statusTone(review)" />
                        </AdminCell>
                        <AdminCell actions>
                            <AdminActionButton
                                tone="primary"
                                :href="route('administrator.session_end_reviews.show', { review: review.id })"
                                :aria-label="`Open session review ${review.reference}`"
                            >Open</AdminActionButton>
                        </AdminCell>
                    </AdminRow>
                </AdminTable>

                <Pagination :meta="reviews.meta" label="Session review pages" @navigate="pager.goToPage" />
            </div>
        </div>
    </div>
</template>
