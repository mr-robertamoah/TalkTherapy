<script setup>
// SCRUM-526: Admin > People > Organisations -- every organisation, searchable by name, legal name or registration
// number, one verification state at a time. Each opens the organisation's own page, where its verification is decided.
// SCRUM-555: 20 a page, the shared filter bar (page, status, search in the URL; AdminListFilters).
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import Pagination from '@/Components/Pagination.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'

defineOptions({ layout: AdminLayout })

defineProps({
    organizations: { type: Object, required: true },
})

const pager = useAdminListFilters('', { only: ['organizations'] })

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

</script>

<template>
    <Head title="Organisations" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Organisations</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">Every organisation on the platform. Open one to see its legal details and the people who run it, and to decide its verification.</p>
        </div>

        <AdminFilterBar
            prop="organizations"
            :list="organizations"
            :option-labels="{ status: 'Verification' }"
            search-label="Search by name, legal name or registration number"
            label="Organisation filters"
        />

        <div class="space-y-4">
            <AdminTable :columns="columns" caption="Organisations" :empty="organizations.data.length === 0" :empty-text="hasListFilters(organizations.filters) ? 'No organisations match.' : 'No organisations yet.'">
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

            <Pagination :meta="organizations.meta" label="Organisation pages" @navigate="pager.goToPage" />
        </div>
    </div>
</template>
