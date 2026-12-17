<script setup>
// SCRUM-387: the old /administrator "users > testimonials" tab as its own page. SCRUM-555: paged, searched and filtered
// on the page itself -- 20 a page, the page, search, status (shown on the site or not) and the day written in the URL
// (AdminListFilters) -- no longer "get more" over the public api.testimonials list.
import { Head } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Alert from '@/Components/Alert.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminTestimonialRow from '@/Components/Admin/AdminTestimonialRow.vue'
import useAlert from '@/Composables/useAlert'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    testimonials: { type: Object, required: true },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
const pager = useAdminListFilters('', { only: ['testimonials'] })

// This page's rows; marking one replaces its row here (it stays on this page until the list is reloaded).
const rows = ref([...props.testimonials.data])
watch(() => props.testimonials, (testimonials) => { rows.value = [...testimonials.data] })

// SCRUM-430: a table.
const columns = [
    { label: 'By' },
    { label: 'Testimonial' },
    { label: 'On the site' },
    { label: 'Actions', srOnly: true },
]

function updated(testimonial) {
    const index = rows.value.findIndex((t) => t.id === testimonial.id)
    if (index !== -1) rows.value.splice(index, 1, testimonial)
    setSuccessAlertData({ message: testimonial.use ? 'The testimonial is now shown on the site.' : 'The testimonial is no longer shown on the site.' })
}
</script>

<template>
    <Head title="Testimonials" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Testimonials</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">What people have written about TalkTherapy, newest first.</p>
        </div>

        <AdminFilterBar
            prop="testimonials"
            :list="testimonials"
            :option-labels="{ status: 'On the site' }"
            dates
            date-label="Written"
            search-label="Search by what it says, or who wrote it"
            label="Testimonial filters"
        />

        <div class="space-y-4">
            <AdminTable
                :columns="columns"
                caption="Testimonials"
                :empty="rows.length === 0"
                :empty-text="hasListFilters(testimonials.filters) ? 'No testimonials match these filters.' : 'No testimonials yet.'"
            >
                <AdminTestimonialRow
                    v-for="testimonial in rows"
                    :key="testimonial.id"
                    :testimonial="testimonial"
                    @updated="updated"
                    @failed="(message) => setFailedAlertData({ message })"
                />
            </AdminTable>

            <Pagination :meta="testimonials.meta" label="Testimonial pages" @navigate="pager.goToPage" />
        </div>
    </div>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
