<script setup>
// SCRUM-526: Admin > People > Organisations -- every organisation, searchable by name, legal name or registration
// number, one verification state at a time (?status=, in the URL). Each opens the organisation's own page, where its
// verification is decided.
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import Pagination from '@/Components/Pagination.vue'
import { searchPage } from '@/Composables/useAdminSearch'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    organizations: { type: Object, required: true },
    search: { type: String, default: '' },
    status: { type: String, default: 'all' },
    statuses: { type: Array, required: true },
})

const labels = {
    all: 'All',
    pending: 'Waiting for verification',
    verified: 'Verified',
    unverified: 'Not verified',
}

const columns = [
    { label: 'Organisation' },
    { label: 'Registration number' },
    { label: 'Verification' },
    { label: 'Billing' },
    { label: 'Created' },
    { label: 'Actions', srOnly: true },
]

function verification(organization) {
    if (organization.pendingVerification) return { label: 'waiting', tone: 'amber' }
    if (organization.verifiedAt) return { label: 'verified', tone: 'green' }

    return { label: 'not verified', tone: 'gray' }
}

function billing(organization) {
    if (organization.billingSuspended) return { label: 'suspended', tone: 'red' }
    if (organization.hasFailedInvoice) return { label: 'failed invoice', tone: 'amber' }

    return { label: 'in good standing', tone: 'gray' }
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString() : '--'
}

function filterBy(status) {
    searchPage('administrator.organizations', props.search, { status: status === 'all' ? undefined : status }, false)
}

function searchFor(term) {
    searchPage('administrator.organizations', term, { status: props.status === 'all' ? undefined : props.status })
}

function goToPage(url) {
    if (url) router.get(url, {}, { preserveScroll: true })
}
</script>

<template>
    <Head title="Organisations" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Organisations</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">Every organisation on the platform. Open one to see its legal details and the people who run it, and to decide its verification.</p>
        </div>

        <AdminSearchBox :model-value="search" label="Search by name, legal name or registration number" @search="searchFor" />

        <div class="flex flex-wrap gap-2" role="group" aria-label="Verification">
            <button
                v-for="option in statuses"
                :key="option"
                type="button"
                class="min-h-[44px] px-3 text-sm rounded-md border transition duration-75"
                :class="status === option ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                :aria-pressed="status === option ? 'true' : 'false'"
                @click="() => filterBy(option)"
            >{{ labels[option] ?? option }}</button>
        </div>

        <div class="space-y-4">
            <AdminTable :columns="columns" caption="Organisations" :empty="organizations.data.length === 0" empty-text="No organisations match.">
                <AdminRow v-for="organization in organizations.data" :key="organization.id">
                    <AdminCell label="Organisation">
                        <Link :href="organization.url" class="font-medium text-gray-900 underline underline-offset-2 decoration-gray-300 hover:decoration-gray-700">{{ organization.name }}</Link>
                        <div v-if="organization.legalName" class="text-xs text-gray-500">{{ organization.legalName }}</div>
                    </AdminCell>
                    <AdminCell label="Registration number" half><span class="break-all">{{ organization.registrationNumber || '--' }}</span></AdminCell>
                    <AdminCell label="Verification" half>
                        <AdminStatusPill :label="verification(organization).label" :tone="verification(organization).tone" />
                    </AdminCell>
                    <AdminCell label="Billing" half>
                        <AdminStatusPill :label="billing(organization).label" :tone="billing(organization).tone" />
                    </AdminCell>
                    <AdminCell label="Created" half><span class="whitespace-nowrap">{{ formatDate(organization.createdAt) }}</span></AdminCell>
                    <AdminCell actions>
                        <AdminActionButton
                            :href="organization.url"
                            :tone="organization.pendingVerification ? 'primary' : 'default'"
                            :aria-label="`${organization.pendingVerification ? 'Review' : 'Open'} ${organization.name}`"
                        >{{ organization.pendingVerification ? 'Review' : 'Open' }}</AdminActionButton>
                    </AdminCell>
                </AdminRow>
            </AdminTable>

            <Pagination :meta="organizations.meta" @navigate="goToPage" />
        </div>
    </div>
</template>
