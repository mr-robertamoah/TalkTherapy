<script setup>
// SCRUM-569 (SCRUM-561 M7): the admin payouts page's counsellor payout history -- its filter bar, table and pager --
// shared by the real list (Counsellor payouts tab, prefix `history`) and the simulated one (Simulated tab, prefix
// `sim_history`), so the two can't drift apart. `list` is the AdminListFilters prop ({ data, meta, filters, options }),
// `prop` its name (the partial reload), `prefix` its name in the URL. In the simulated list, a succeeded payout reads
// "Simulated: not sent" (SCRUM-565).
import AdminInvolvedNote from '@/Components/Admin/AdminInvolvedNote.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import Pagination from '@/Components/Pagination.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { formatUtc } from '@/Support/commissionFree.js'
import { hasListFilters } from '@/Support/adminListFilters.js'
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'
import { payoutStatusTone, simulatedPayoutLabel } from '@/Support/adminPayouts.js'

const props = defineProps({
    list: { type: Object, required: true },
    prop: { type: String, required: true },
    prefix: { type: String, required: true },
    caption: { type: String, default: 'Payout history' },
    simulated: { type: Boolean, default: false },
})

const pager = useAdminListFilters(props.prefix, { only: [props.prop] })

const columns = [
    { label: 'Counsellor' },
    { label: 'Amount' },
    { label: 'Status' },
    { label: 'Initiated by' },
    { label: 'Reference' },
    { label: 'Failure reason' },
    { label: 'Date' },
]
</script>

<template>
    <div class="space-y-4">
        <AdminFilterBar
            :prefix="prefix"
            :prop="prop"
            :list="list"
            dates
            date-label="Made"
            search-label="Search by the counsellor's name or username, or the reference"
            :label="`${caption} filters`"
        />

        <AdminTable :columns="columns" :caption="caption" :empty="!list.data.length" :empty-text="hasListFilters(list.filters) ? 'No payouts match these filters.' : (simulated ? 'No simulated payouts yet.' : 'No payouts yet.')">
            <AdminRow v-for="payout in list.data" :key="payout.id">
                <!-- SCRUM-589: a payout of a counsellor the viewer is too close to (their own profile, a ward's, or one
                     caring for them or a ward): only that it exists. -->
                <AdminCell v-if="payout.involved" label="Payout">
                    <AdminInvolvedNote counsellor />
                </AdminCell>
                <template v-else>
                    <AdminCell label="Counsellor"><span class="font-medium text-gray-900">{{ payout.counsellorName }}</span></AdminCell>
                    <AdminCell label="Amount" half>
                        {{ formatMoney(payout.amount, payout.currency) }}
                        <div v-if="payout.isSimulated" class="mt-1"><SimulatedBadge :label="simulatedPayoutLabel(payout)" /></div>
                    </AdminCell>
                    <AdminCell label="Status" half><AdminStatusPill :label="payout.status.toLowerCase()" :tone="payoutStatusTone(payout.status)" /></AdminCell>
                    <AdminCell label="Initiated by" half>{{ payout.initiatedBy }}</AdminCell>
                    <AdminCell label="Reference"><span class="break-all">{{ payout.reference }}</span></AdminCell>
                    <AdminCell :label="payout.failureMessage ? 'Failure reason' : ''"><span class="text-red-700">{{ payout.failureMessage }}</span></AdminCell>
                    <AdminCell label="Date" half><span class="whitespace-nowrap">{{ formatUtc(payout.createdAt) }}</span></AdminCell>
                </template>
            </AdminRow>
        </AdminTable>

        <Pagination :meta="list.meta" :label="`${caption} pages`" @navigate="pager.goToPage" />
    </div>
</template>
